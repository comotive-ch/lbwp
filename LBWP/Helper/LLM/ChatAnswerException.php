<?php

namespace LBWP\Helper\LLM;

use RuntimeException;

/**
 * The service answered, but the answer is unusable for this input (truncated, refused, invalid JSON).
 * Callers can skip the input and go on, unlike with service errors.
 * @package LBWP\Helper\LLM
 */
class ChatAnswerException extends RuntimeException
{
}
