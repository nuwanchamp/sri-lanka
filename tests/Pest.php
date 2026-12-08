<?php

// Test policy: Use Pest for new tests; convert legacy PHPUnit tests only when touched.

use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');
