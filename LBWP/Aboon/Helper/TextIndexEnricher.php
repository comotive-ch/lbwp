<?php

namespace LBWP\Aboon\Helper;

use LBWP\Helper\LLM\ChatAnswerException;
use LBWP\Helper\LLM\ChatModel;
use RuntimeException;

/**
 * Generates synonyms, plurals, keywords and a summary of a post with a chat model, for the search text index.
 * Product like posts (little content, much meta) get a reduced prompt, long content a full one, the rest nothing.
 * @package LBWP\Aboon\Helper
 */
class TextIndexEnricher
{
  const string MODE_NONE = 'none';
  const string MODE_REDUCED = 'reduced';
  const string MODE_FULL = 'full';
  const int MAX_TOKENS = 900;
  const int RETRY_MAX_TOKENS = 2000;
  const int FULL_CONTENT_CHARS = 5000;
  const string REDUCED_INSTRUCTIONS = 'Du ergänzt den Suchindex eines Online-Shops. Sprache: Deutsch (Schweiz: ss statt ß, Umlaute ä/ö/ü normal).' . PHP_EOL .
    'Begriffe immer kommagetrennt, keine Wiederholungen.' . PHP_EOL .
    'Erzeuge zu Titel und Produktdaten:' . PHP_EOL .
    '- synonyms: max. 12 Synonyme von Wörtern in Titel und Produktdaten, die dort nicht vorkommen.' . PHP_EOL .
    '- plurals: max. 10 Plurale von Namenswörtern und Synonymen aus Titel/Produktdaten.' . PHP_EOL .
    '- excerpt: Zusammenfassung des Produkts in 1-2 Sätzen.' . PHP_EOL .
    'Erfinde keine Eigenschaften, die nicht in den Daten stehen.';
  const string FULL_INSTRUCTIONS = 'Du ergänzt den Suchindex einer Website. Sprache: Deutsch (Schweiz: ss statt ß, Umlaute ä/ö/ü normal).' . PHP_EOL .
    'Begriffe immer kommagetrennt, keine Wiederholungen.' . PHP_EOL .
    'Analysiere Titel, Zusammenfassung (optional) und Inhalt und erzeuge:' . PHP_EOL .
    '- synonyms: max. 15 passende Synonyme zu Schlüsselwörtern des Inhalts, die nicht im Inhalt vorkommen.' . PHP_EOL .
    '- plurals: max. 15 Plurale von Schlüsselwörtern und Wortalternativen.' . PHP_EOL .
    '- meta: max. 15 weitere für eine Suche relevante Stichwörter (Marken, Modelle, Fachbegriffe).' . PHP_EOL .
    '- excerpt: Zusammenfassung des Inhalts in max. 3 Sätzen.';
  const array SCHEMA_PROPERTIES = [
    'synonyms' => ['type' => 'string'],
    'plurals' => ['type' => 'string'],
    'meta' => ['type' => 'string'],
    'excerpt' => ['type' => 'string']
  ];
  private ChatModel $model;

  /**
   * @param ChatModel $model the chat model generating the content
   */
  public function __construct(ChatModel $model)
  {
    $this->model = $model;
  }

  /**
   * @return ChatModel the chat model of this enricher
   */
  public function getModel(): ChatModel
  {
    return $this->model;
  }

  /**
   * Decides which prompt fits the post, by the amount of content and meta
   * @param array $post post with post_title, post_excerpt and post_content
   * @param string $meta the locally generated index meta
   * @return string one of the MODE_* constants
   */
  public static function getMode(array $post, string $meta): string
  {
    $contentLength = strlen($post['post_content']);
    $metaLength = strlen($meta);
    $fullLength = strlen($post['post_title'] . $post['post_excerpt']) + $contentLength + $metaLength;

    if ($contentLength < 100 && ($fullLength > 300 || $metaLength > 120)) {
      return self::MODE_REDUCED;
    }
    if ($fullLength > 1500 && $fullLength < 8000) {
      return self::MODE_FULL;
    }

    return self::MODE_NONE;
  }

  /**
   * Fingerprint of everything the generated content depends on, to only regenerate after a relevant change
   * @param array $post post with post_title, post_excerpt and post_content
   * @param string $meta the locally generated index meta
   * @return string md5 hash
   */
  public static function getInputHash(array $post, string $meta): string
  {
    return md5($post['post_title'] . "\0" . $post['post_excerpt'] . "\0" . $post['post_content'] . "\0" . $meta);
  }

  /**
   * Generates the index fields, empty strings if the post doesn't qualify
   * @param array $post post with post_title, post_excerpt and post_content
   * @param string $meta the locally generated index meta
   * @return array synonyms, plurals, meta and excerpt_ai as strings
   * @throws ChatAnswerException if the answer is unusable even with a larger token budget
   * @throws RuntimeException if the model service fails
   */
  public function enrich(array $post, string $meta): array
  {
    $mode = self::getMode($post, $meta);
    $empty = ['synonyms' => '', 'plurals' => '', 'meta' => '', 'excerpt_ai' => ''];
    if ($mode === self::MODE_NONE) {
      return $empty;
    }

    if ($mode === self::MODE_REDUCED) {
      $properties = array_diff_key(self::SCHEMA_PROPERTIES, ['meta' => true]);
      $instructions = self::REDUCED_INSTRUCTIONS;
      $input = 'Titel: ' . $post['post_title'] . PHP_EOL . 'Produktdaten: ' . $meta;
    } else {
      $properties = self::SCHEMA_PROPERTIES;
      $instructions = self::FULL_INSTRUCTIONS;
      $input = 'Titel: ' . $post['post_title'] . PHP_EOL .
        'Zusammenfassung: ' . $post['post_excerpt'] . PHP_EOL .
        'Inhalt: ' . mb_substr($post['post_content'], 0, self::FULL_CONTENT_CHARS);
    }

    $schema = [
      'type' => 'object',
      'properties' => $properties,
      'required' => array_keys($properties),
      'additionalProperties' => false
    ];
    try {
      $data = $this->model->generateJson($instructions, $input, $schema, self::MAX_TOKENS);
    } catch (ChatAnswerException) {
      $data = $this->model->generateJson($instructions, $input, $schema, self::RETRY_MAX_TOKENS);
    }

    return [
      'synonyms' => $this->toText($data['synonyms'] ?? ''),
      'plurals' => $this->toText($data['plurals'] ?? ''),
      'meta' => $this->toText($data['meta'] ?? ''),
      'excerpt_ai' => $this->toText($data['excerpt'] ?? '')
    ];
  }

  /**
   * Models sometimes answer lists instead of strings
   * @param mixed $value a string or a list of strings
   * @return string the value as space separated text
   */
  private function toText(mixed $value): string
  {
    if (is_array($value)) {
      $value = implode(' ', array_filter($value, 'is_scalar'));
    }

    return is_scalar($value) ? trim((string) $value) : '';
  }
}
