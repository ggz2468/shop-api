<?php

namespace Tests\Feature;

use App\Enums\Order\PaymentMethod;
use App\Enums\Order\PaymentStatus;
use App\Enums\Order\Status as OrderStatus;
use App\Enums\PaymentTransaction\Provider;
use App\Enums\PaymentTransaction\Status as TransactionStatus;
use App\Models\Member;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\ProductVariant;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\RunsConcurrentRequests;
use Tests\TestCase;

class OrderPaymentTransactionConcurrencyTest extends TestCase
{
    use RefreshDatabase;
    use RunsConcurrentRequests;

    private const string CONNECTION = 'payment_transaction_concurrency';

    private string $originalConnection;

    private ConnectionInterface $connection;

    private Member $member;

    private Order $order;

    private string $token;

    /** @var array<int, ProductVariant> */
    private array $variants = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = config('database.default');
        $this->assertSame('mysql', DB::connection()->getDriverName(), 'These tests require MySQL row locks and independent connections.');
        config()->set('database.connections.'.self::CONNECTION, config('database.connections.'.$this->originalConnection));
        DB::purge(self::CONNECTION);
        DB::setDefaultConnection(self::CONNECTION);
        $this->connection = DB::connection(self::CONNECTION);

        // Child processes cannot see fixtures inside RefreshDatabase's outer transaction.
        $this->member = Member::factory()->create();
        $this->order = Order::factory()->for($this->member)->create([
            'status' => OrderStatus::STOCKING->value,
            'payment_method' => PaymentMethod::CREDIT_CARD->value,
            'payment_status' => PaymentStatus::UNPAID->value,
        ]);
        $this->token = $this->member->createToken('payment-transaction-concurrency-test')->plainTextToken;
    }

    protected function tearDown(): void
    {
        try {
            $this->stopRequestProcesses();

            if (isset($this->connection)) {
                if ($this->connection->transactionLevel() > 0) {
                    $this->connection->rollBack();
                }

                if (isset($this->order)) {
                    $this->order->paymentTransactions()->delete();
                    $this->order->orderDetails()->delete();
                    $this->order->delete();
                }

                foreach ($this->variants as $variant) {
                    $variant->forceDelete();
                    $this->connection->table('products')->where('id', $variant->product_id)->delete();
                    $this->connection->table('product_specs')->where('id', $variant->product_spec_id)->delete();
                }

                if (isset($this->member)) {
                    $this->member->tokens()->delete();
                    $this->member->forceDelete();
                }

                $this->connection->disconnect();
            }
        } finally {
            if (isset($this->originalConnection)) {
                DB::setDefaultConnection($this->originalConnection);
            }

            parent::tearDown();
        }
    }

    /**
     * 建立付款交易: 等待訂單鎖的 HTTP 請求須在另一連線提交交易後回傳衝突。
     */
    public function test_concurrent_request_waits_for_order_lock_and_does_not_create_a_second_active_payment_transaction(): void
    {
        $this->connection->beginTransaction();
        Order::query()->lockForUpdate()->findOrFail($this->order->id);

        $process = $this->startPaymentRequest();
        $this->assertRequestWaitsForOrderLock($process);

        PaymentTransaction::factory()->for($this->order)->create([
            'status' => TransactionStatus::PENDING->value,
        ]);
        $this->connection->commit();

        $response = $this->response($process);
        $this->assertSame(409, $response['status']);
        $this->assertSame('已有進行中的付款交易。', $response['body']['message']);
        $this->assertSame(1, $this->order->paymentTransactions()->count());
    }

    /**
     * 付款重試並行: 兩個真實 HTTP 請求透過訂單鎖序列化，僅建立一筆新待付款交易。
     */
    public function test_payment_retry_control_serializes_two_real_requests_at_the_order_lock(): void
    {
        $this->createFailedPayment();
        foreach ([10, 20] as $stock) {
            $variant = ProductVariant::factory()->create(['stock_quantity' => $stock]);
            $this->variants[] = $variant;
            $this->order->orderDetails()->create([
                'product_variant_id' => $variant->id,
                'product_name' => 'Payment retry concurrency product',
                'product_sku' => $variant->sku,
                'product_color' => 'black',
                'product_size' => 1,
                'product_price' => 250,
                'quantity' => 2,
                'subtotal' => 500,
            ]);
        }

        $first = $this->startPaymentRequest('order');
        $this->waitForMarker($first, 'ORDER_LOCKED');
        $second = $this->startPaymentRequest();
        $this->assertRequestWaitsForOrderLock($second);
        $this->continueRequest($first);

        $firstResult = $this->response($first);
        $secondResult = $this->response($second);

        $this->assertSame(201, $firstResult['status']);
        $this->assertSame(409, $secondResult['status']);
        $this->assertOrderFirstLocking($firstResult['trace']);
        $this->assertOrderFirstLocking($secondResult['trace']);
        $this->assertSame(2, $this->order->paymentTransactions()->count());
        $this->assertSame(1, $this->order->paymentTransactions()->where('status', TransactionStatus::PENDING->value)->count());
        $this->assertSame([10, 20], array_map(fn (ProductVariant $variant) => $variant->refresh()->stock_quantity, $this->variants));
    }

    /**
     * 付款重試並行: 第一個請求新增交易後回滾，等待訂單鎖的第二個請求仍能建立交易。
     */
    public function test_waiting_payment_retry_succeeds_after_the_first_request_rolls_back(): void
    {
        $previous = $this->createFailedPayment();
        $previousPayment = $previous->refresh()->getAttributes();

        $first = $this->startPaymentRequest('payment-insert-failure');
        $this->waitForMarker($first, 'PAYMENT_INSERTED:');
        $this->assertSame(1, preg_match('/^PAYMENT_INSERTED:(\d+)$/m', $first->getOutput(), $insert));
        $rolledBackId = (int) $insert[1];

        $second = $this->startPaymentRequest();
        $this->assertRequestWaitsForOrderLock($second);
        $this->continueRequest($first);

        $firstResult = $this->response($first);
        $secondResult = $this->response($second);

        $this->assertStringContainsString('PAYMENT_INSERT_SQL_ERROR:1054', $first->getOutput());
        $this->assertSame(500, $firstResult['status']);
        $this->assertSame(['message' => '付款交易建立失敗，請稍後再試。', 'data' => null], $firstResult['body']);
        $this->assertSame(201, $secondResult['status']);
        $this->assertOrderFirstLocking($firstResult['trace']);
        $this->assertOrderFirstLocking($secondResult['trace']);
        $this->assertSame(PaymentStatus::UNPAID->value, $this->order->refresh()->payment_status);
        $this->assertSame($previousPayment, $previous->refresh()->getAttributes());
        $this->assertFalse($this->order->paymentTransactions()->whereKey($rolledBackId)->exists());
        $this->assertSame(2, $this->order->paymentTransactions()->count());
        $pending = $this->order->paymentTransactions()->where('status', TransactionStatus::PENDING->value)->sole();
        $this->assertSame($pending->id, $secondResult['body']['data']['payment_transaction_id']);
    }

    private function createFailedPayment(): PaymentTransaction
    {
        $this->order->update(['payment_status' => PaymentStatus::FAILED->value]);

        return PaymentTransaction::factory()->for($this->order)->create([
            'provider' => Provider::ECPAY->value,
            'status' => TransactionStatus::FAILED->value,
        ]);
    }

    private function assertRequestWaitsForOrderLock(Process $process): void
    {
        $this->waitForMarker($process, 'BEFORE_ORDER_LOCK');
        $this->assertSame(1, preg_match('/^CONNECTION_ID:(\d+)$/m', $process->getOutput(), $connection));
        $deadline = hrtime(true) + 5_000_000_000;

        // The row is still locked; observe MySQL executing this worker's lock query.
        do {
            $query = $this->connection->table('information_schema.PROCESSLIST')
                ->where('ID', (int) $connection[1])
                ->value('INFO');
            if (is_string($query) && str_contains(strtolower($query), 'for update')) {
                $this->assertStringNotContainsString('ORDER_LOCKED', $process->getOutput());

                return;
            }

            usleep(10000);
        } while ($process->isRunning() && hrtime(true) < $deadline);

        $this->fail('MySQL did not receive the second order lock query while the first transaction was open. '.$process->getOutput());
    }

    private function assertOrderFirstLocking(array $trace): void
    {
        $this->assertNotEmpty($trace);
        $this->assertSame('order-lock', $trace[0]['operation']);

        foreach ($trace as $entry) {
            $this->assertGreaterThan(0, $entry['transaction_level'], 'Every order lock and related write must be inside a transaction.');
            $this->assertNotSame('stock-write', $entry['operation'], 'Payment retries must not write stock.');
        }
    }

    private function startPaymentRequest(string $pauseAt = ''): Process
    {
        $script = self::requestGateScript().<<<'PHP'
require $argv[1].'/vendor/autoload.php';
$app = require $argv[1].'/bootstrap/app.php';
$kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config()->set(json_decode($argv[5], true, flags: JSON_THROW_ON_ERROR));
\Illuminate\Support\Facades\Http::preventStrayRequests();
$connection = \Illuminate\Support\Facades\DB::connection();
$connection->statement('SET SESSION innodb_lock_wait_timeout = 10');
echo 'CONNECTION_ID:'.$connection->scalar('SELECT CONNECTION_ID()')."\n";
flush();

$orderLock = static fn (string $sql): bool => (bool) preg_match('/^select\b.*?\bfrom\s+`?orders`?\b.*\bfor update\b/is', $sql);
$connection->beforeExecuting(static function ($sql) use ($orderLock): void {
    if ($orderLock($sql)) {
        echo "BEFORE_ORDER_LOCK\n";
        flush();
    }
});
$trace = [];
\Illuminate\Support\Facades\DB::listen(static function ($query) use ($argv, $orderLock, $gate, &$trace): void {
    $locked = $orderLock($query->sql);
    if (! $locked && ! preg_match('/^(?:update|insert\s+into|delete\s+from)\s+`?(orders|payment_transactions|product_variants)`?\b/i', $query->sql, $write)) {
        return;
    }
    $trace[] = [
        'operation' => $locked ? 'order-lock' : ($write[1] === 'product_variants' ? 'stock-write' : 'write'),
        'transaction_level' => $query->connection->transactionLevel(),
    ];
    if ($locked) {
        echo "ORDER_LOCKED\n";
        flush();
        if ($argv[4] === 'order') {
            $gate();
        }
    }
    if ($argv[4] === 'payment-insert-failure' && preg_match('/^insert into `?payment_transactions`?\s/i', $query->sql)) {
        $id = (int) $query->connection->getPdo()->lastInsertId();
        echo "PAYMENT_INSERTED:{$id}\n";
        flush();
        $gate();
        try {
            $query->connection->statement('UPDATE payment_transactions SET payment_retry_test_missing_column = 1 WHERE id = ?', [$id]);
        } catch (\Illuminate\Database\QueryException $exception) {
            echo 'PAYMENT_INSERT_SQL_ERROR:'.$exception->errorInfo[1]."\n";
            flush();
            throw $exception;
        }
    }
});

$request = \Illuminate\Http\Request::create('/api/orders/'.$argv[2].'/payment-transactions', 'POST', [], [], [], [
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.$argv[3],
]);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);
echo 'RESULT:'.json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
    'trace' => $trace,
], JSON_THROW_ON_ERROR)."\n";
PHP;

        return $this->startRequestProcess($script, [
            (string) $this->order->id,
            $this->token,
            $pauseAt,
            json_encode([
                'app.debug' => false,
                'cache.default' => 'array',
                'session.driver' => 'array',
                'queue.default' => 'sync',
                'services.payment.default_provider' => Provider::ECPAY->value,
                'services.ecpay.merchant_id' => '3002599',
                'services.ecpay.hash_key' => 'spPjZn66i0OhqJsQ',
                'services.ecpay.hash_iv' => 'hT5OJckN45isQTTs',
                'services.ecpay.payment_action_url' => 'https://payment-stage.ecpay.com.tw/Cashier/AioCheckOut/V5',
                'services.ecpay.return_url' => 'http://localhost/api/payment-callbacks/ecpay',
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
