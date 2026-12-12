<?php

namespace LBWP\Helper\LLM;


/**
 * Chat client for the OpenAI chat completions API with structured outputs. Needs
 * LBWP_AI_SEARCH_TEXT_INDEX_CHATGPT_SECRET, the model is overridable with LBWP_OPENAI_CHAT_MODEL.
 * @package LBWP\Helper\LLM
 */
class OpenAiChat extends HttpChatModel
{
  const string KEY = 'openai';
  const string URL = 'https://api.openai.com/v1/chat/completions';
  const string DEFAULT_MODEL = 'gpt-6-luna';
  private string $model;

  /**
   * @param string $apiSecret the api key
   * @param string $model the model name
   * @param int $timeout request timeout in seconds
   */
  public function __construct(string $apiSecret = '', string $model = '', int $timeout = 300)
  {
    if ($apiSecret === '' && defined('LBWP_AI_SEARCH_TEXT_INDEX_CHATGPT_SECRET')) {
      $apiSecret = LBWP_AI_SEARCH_TEXT_INDEX_CHATGPT_SECRET;
    }
    if ($model === '') {
      $model = defined('LBWP_OPENAI_CHAT_MODEL') ? LBWP_OPENAI_CHAT_MODEL : self::DEFAULT_MODEL;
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
   * Reasoning models reject sampling parameters, so only the effort is set
   * @param string $instructions the static system instructions
   * @param string $input the variable user input
   * @param array $schema JSON schema of the answer object
   * @param int $maxTokens maximum output tokens (reasoning tokens count too, hence the headroom)
   * @return array the request body
   */
  protected function getRequestBody(string $instructions, string $input, array $schema, int $maxTokens): array
  {
    return [
      'model' => $this->model,
      'reasoning_effort' => 'low',
      'max_completion_tokens' => $maxTokens * 4,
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
      throw new ChatAnswerException('OpenAI answer truncated at max_completion_tokens');
    }
    if (!empty($choice['message']['refusal'])) {
      throw new ChatAnswerException('OpenAI refused: ' . $choice['message']['refusal']);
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
}
