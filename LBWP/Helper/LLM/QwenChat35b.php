<?php

namespace LBWP\Helper\LLM;


/**
 * Chat client for qwen4-35b-a3b (vLLM on the DGX) behind the kirkland gateway. Uses the same url and key as
 * QwenEmbedder4b (LBWP_QWEN_EMBEDDER_4B_SERVICE_URL, LBWP_QWEN_EMBEDDER_4B_API_SECRET). vLLM enforces the
 * JSON schema while generating. Max 8 parallel requests per key, more are answered with 429 (retried).
 * @package LBWP\Helper\LLM
 */
class QwenChat35b extends HttpChatModel
{
  const string KEY = 'qwen4';
  const string MODEL = 'qwen4-35b-a3b';

  /**
   * @param string $baseUrl the API base url without /chat/completions
   * @param string $apiSecret the bearer key of the calling server
   * @param int $timeout request timeout in seconds
   */
  public function __construct(string $baseUrl = '', string $apiSecret = '', int $timeout = 300)
  {
    if ($baseUrl === '' && defined('LBWP_QWEN_EMBEDDER_4B_SERVICE_URL')) {
      $baseUrl = LBWP_QWEN_EMBEDDER_4B_SERVICE_URL;
    }
    if ($apiSecret === '' && defined('LBWP_QWEN_EMBEDDER_4B_API_SECRET')) {
      $apiSecret = LBWP_QWEN_EMBEDDER_4B_API_SECRET;
    }

    parent::__construct($baseUrl === '' ? '' : rtrim($baseUrl, '/') . '/chat/completions', $apiSecret, $timeout);
  }

  /**
   * @return string the model key
   */
  public function getKey(): string
  {
    return self::KEY;
  }

  /**
   * Thinking is turned off, it costs many tokens and seconds without helping extraction tasks
   * @param string $instructions the static system instructions
   * @param string $input the variable user input
   * @param array $schema JSON schema of the answer object
   * @param int $maxTokens maximum output tokens
   * @return array the request body
   */
  protected function getRequestBody(string $instructions, string $input, array $schema, int $maxTokens): array
  {
    return [
      'model' => self::MODEL,
      'reasoning_effort' => 'none',
      'temperature' => 0.2,
      'max_tokens' => $maxTokens,
      'messages' => [
        ['role' => 'system', 'content' => $instructions],
        ['role' => 'user', 'content' => $input]
      ],
      'response_format' => [
        'type' => 'json_schema',
        'json_schema' => ['name' => 'answer', 'strict' => true, 'schema' => $schema]
      ]
    ];
  }

  /**
   * @param array $response the decoded response
   * @return string the answer text
   */
  protected function getAnswerText(array $response): string
  {
    $choice = $response['choices'][0] ?? [];
    if (($choice['finish_reason'] ?? '') === 'length') {
      throw new ChatAnswerException('Qwen answer truncated at max_tokens');
    }

    return (string) ($choice['message']['content'] ?? '');
  }

  /**
   * @return array the auth header
   */
  protected function getHeaders(): array
  {
    return ['Authorization: Bearer ' . $this->apiSecret];
  }

  /**
   * The gateway only allows our servers, local development goes through the squid proxy
   * @return bool always true
   */
  protected function useProxy(): bool
  {
    return true;
  }
}
