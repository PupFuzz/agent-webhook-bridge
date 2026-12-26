<?php

namespace Tests\Fixtures;

use App\Bridge\Contracts\Classifier;
use App\Bridge\Dispatch\ClassifyContext;
use App\Bridge\Dispatch\ClassifyResult;
use RuntimeException;

/** Always throws — exercises dispatch case (A): record error, ack 200. */
class ThrowingClassifier implements Classifier
{
    public function classify(ClassifyContext $ctx): ClassifyResult
    {
        throw new RuntimeException('classifier boom');
    }
}
