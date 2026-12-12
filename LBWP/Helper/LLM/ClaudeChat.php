<?php

namespace LBWP\Helper\LLM;


/**
 * Chat client for the Claude Messages API with structured outputs (output_config.format). Needs
 * LBWP_ANTHROPIC_API_SECRET, the model is overridable with LBWP_CLAUDE_CHAT_MODEL (e.g. claude-haiku-5-5).
 * Raw curl like the other chat models, as LBWP ships no composer SDKs.
 * @package LBWP\Helper\LLM
 */
class ClaudeChat extends HttpChatModel
{
  const string KEY = 'claude';
  const string URL = 'https://api.anthropic.com/v1/messages';
  const string API_VERSION = '2026-10-21';
  const string DEFAULT_MODEL = 'claude-opus-5-5';
  /**
   * Server side fallback to another model if a safety classifier declines the request
   */
  const string FALLBACK_BETA = 'server-side-fallback-2026-07-01';
  private string $model;

  /**
   * @param string $apiSecret the api key
   * @param string $model the model id
   * @param int $timeout request timeout in seconds
   */
  public function __construct(string $apiSecret = '', string $model = '', int $timeout = 300)
  {
    if ($apiSecret === '' && defined('LBWP_ANTHROPIC_API_SECRET')) {
      $apiSecret = LBWP_ANTHROPIC_API_SECRET;
    }
    if ($model === '') {
      $model = defined('LBWP_CLAUDE_CHAT_MODEL') ? LBWP_CLAUDE_CHAT_MODEL : self::DEFAULT_MODEL;
    }

    $this->model = $model;
    parent::__construct(self::URL, $apiSecret, $timeout);
  }

  /**
   * @return string the model key
   */
  public function getKey(): string
  {
    return self::KEY;
  }

  /**
   * Thinking can't be turned off on current models, low effort keeps it short. Sampling parameters are
   * rejected since API version 2026-10-21. max_tokens includes thinking, hence the headroom.
   * @param string $instructions the static system instructions
   * @param string $input the variable user input
   * @param array $schema JSON schema of the answer object
   * @param int $maxTokens maximum output tokens of the answer
   * @return array the request body
   */
  protected function getRequestBody(string $instructions, string $input, array $schema, int $maxTokens): array
  {
    return [
      'model' => $this->model,
      'max_tokens' => $maxTokens * 4,
      'fallbacks' => 'default',
      'system' => $instructions,
      'messages' => [
        ['role' => 'user', 'content' => $input]
      ],
      'output_config' => [
        'effort' => 'low',
        'format' => ['type' => 'json_schema', 'schema' => $schema]
      ]
    ];
  }

  /**
   * @param array $response the decoded response
   * @return string the text of the first text block
   */
  protected function getAnswerText(array $response): string
  {
    $stopReason = $response['stop_reason'] ?? '';
    if ($stopReason === 'refusal' || $stopReason === 'max_tokens') {
      throw new ChatAnswerException('Claude stopped with ' . $stopReason);
    }

    foreach ($response['content'] ?? [] as $block) {
      if (($block['type'] ?? '') === 'text') {
        return (string) $block['text'];
      }
    }

    return '';
  }

  /**
   * @return array auth, version and beta headers
   */
  protected function getHeaders(): array
  {
    return [
      'x-api-key: ' . $this->apiSecret,
      'anthropic-version: ' . self::API_VERSION,
      'anthropic-beta: ' . self::FALLBACK_BETA
    ];
  }
}
