<?php

namespace LBWP\Helper\LLM;

use RuntimeException;

/**
 * Common contract of chat completion services used for batch jobs, e.g. to enrich the search text index.
 * Implementations return schema conforming JSON, so callers never parse free text.
 * @package LBWP\Helper\LLM
 */
interface ChatModel
{
  /**
   * Tells if the credentials of the service are configured on this server (no request is made)
   * @return bool true if the service can be called
   */
  public function isConfigured(): bool;

  /**
   * Returns a short key that identifies the model, stored with generated data to know where it came from
   * @return string the model key, max 20 chars
   */
  public function getKey(): string;

  /**
   * Generates a JSON object conforming to the given schema
   * @param string $instructions the static system instructions (kept first, so prefix caches can reuse them)
   * @param string $input the variable user input
   * @param array $schema JSON schema of an object with all properties required and additionalProperties false
   * @param int $maxTokens maximum output tokens of the answer
   * @return array the decoded object
   * @throws RuntimeException if the service fails or the answer is no valid JSON
   */
  public function generateJson(string $instructions, string $input, array $schema, int $maxTokens = 800): array;

  /**
   * Sets the maximum duration of subsequent requests
   * @param int $seconds the request timeout in seconds
   * @return void
   */
  public function setTimeout(int $seconds): void;
}
