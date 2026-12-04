<?php

namespace App\Exceptions;

// Thrown when the daily or monthly AI spend limit is reached.
// GenerateProductSeoJob catches this and re-queues the job for tomorrow
// instead of marking it as a permanent failure.
class BudgetLimitException extends \RuntimeException {}
