<?php

namespace App\Support;

use Closure;
use Illuminate\Cache\CacheManager;

final class MemberCartLock
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $operation
     * @return TResult
     */
    public static function run(CacheManager $cache, int $memberId, Closure $operation): mixed
    {
        return $cache->lock("checkout:member:{$memberId}", 10)->block(3, $operation);
    }
}
