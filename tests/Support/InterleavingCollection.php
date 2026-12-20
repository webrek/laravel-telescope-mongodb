<?php

namespace TelescopeMongoDB\Driver\Tests\Support;

use Closure;
use MongoDB\BulkWriteResult;
use MongoDB\Collection;

/** Runs another writer between the first operation and the rest of one bulk. */
class InterleavingCollection extends Collection
{
    public ?Closure $afterFirstOperation = null;

    public function bulkWrite(array $operations, array $options = []): BulkWriteResult
    {
        $interleave = $this->afterFirstOperation;
        if ($interleave === null || $operations === []) {
            return parent::bulkWrite($operations, $options);
        }

        $this->afterFirstOperation = null;
        $first = array_shift($operations);
        $result = parent::bulkWrite([$first], $options);
        $interleave();

        // Repository callers do not consume the aggregate result of this test fixture.
        return $operations === [] ? $result : parent::bulkWrite(array_values($operations), $options);
    }
}
