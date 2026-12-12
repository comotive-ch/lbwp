<?php

namespace LBWP\Helper\LLM;

use CurlHandle;
use RuntimeException;

/**
 * Base of curl based chat models: reuses one connection per endpoint and key, retries transient errors and
 * decodes the JSON answer. Subclasses only build the request body and extract the answer text.
 * @package LBWP\Helper\LLM
 */
abstract class HttpChatModel implements ChatModel
{
  /**
   * Status codes worth a retry: rate limit / concurrency limit, and gateway errors while a model server restarts
   */
  const array RETRY_STATUS_CODES = [429, 500, 502, 503, 504, 529];
  /**
   * Seconds to wait before each retry, the number of entries is the number of retries
   */
  const array RETRY_DELAYS = [2, 8, 20];
  /**
   * Shared over all instances, so the TLS connection is kept alive for the whole PHP process
   * @var CurlHandle[]
   */
  private static array $curlHandles = [];
  protected string $url;
  protected string $apiSecret;
  protected int $timeout;

  /**
   * @param string $url full url of the chat endpoint
   * @param string $apiSecret the api key
   * @param int $timeout request timeout in seconds
   */
  public function __construct(string $url, string $apiSecret, int $timeout = 300)
  {
    $this->url = $url;
    $this->apiSecret = $apiSecret;
    $this->timeout = $timeout;
  }

  /**
   * @return bool true if url and key are given
   */
  public function isConfigured(): bool
  {
    return strlen($this->url) > 0 && strlen($this->apiSecret) > 0;
  }

  /**
   * @param int $seconds the request timeout in seconds
   * @return void
   */
  public function setTimeout(int $seconds): void
  {
    $this->timeout = $seconds;
  }

  /**
   * @param string $instructions the static system instructions
   * @param string $input the variable user input
   * @param array $schema JSON schema of the answer object
   * @param int $maxTokens maximum output tokens
   * @return array the decoded answer
   */
  public function generateJson(string $instructions, string $input, array $schema, int $maxTokens = 800): array
  {
    $response = $this->request($this->getRequestBody($instructions, $input, $schema, $maxTokens));
    $content = $this->getAnswerText($response);
    // Models without enforced schema sometimes wrap the object in a markdown code fence
    if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/is', $content, $matches)) {
      $content = $matches[1];
    }

    $data = json_decode($content, true);
    if (!is_array($data)) {
      throw new ChatAnswerException(static::class . ' answer is no valid JSON: ' . substr($content, 0, 300));
    }

    return $data;
  }

  /**
   * Builds the provider specific request body
   * @param string $instructions the static system instructions
   * @param string $input the variable user input
   * @param array $schema JSON schema of the answer object
   * @param int $maxTokens maximum output tokens
   * @return array the body, sent as JSON
   */
  abstract protected function getRequestBody(string $instructions, string $input, array $schema, int $maxTokens): array;

  /**
   * Extracts the answer text from the decoded response
   * @param array $response the decoded response body
   * @return string the JSON answer text
   * @throws ChatAnswerException if the answer is missing, truncated or refused
   */
  abstract protected function getAnswerText(array $response): string;

  /**
   * Returns the provider specific headers, without content type
   * @return array list of header lines
   */
  abstract protected function getHeaders(): array;

  /**
   * Tells if requests need to go through the squid proxy (only for our own, ip restricted services on local dev)
   * @return bool true to use the proxy
   */
  protected function useProxy(): bool
  {
    return false;
  }

  /**
   * Sends the body and retries transient errors with increasing delays
   * @param array $body the request body
   * @return array the decoded response
   */
  protected function request(array $body): array
  {
    $curl = $this->getCurlHandle();
    curl_setopt($curl, CURLOPT_TIMEOUT, $this->timeout);
    curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body));

    $attempt = 0;
    while (true) {
      $response = curl_exec($curl);
      $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
      $error = curl_error($curl);
      $retryable = $error === '' ? in_array($httpCode, self::RETRY_STATUS_CODES) : $httpCode === 0 && curl_errno($curl) !== CURLE_OPERATION_TIMEDOUT;
      if (!$retryable || $attempt >= count(self::RETRY_DELAYS)) {
        break;
      }
      sleep(self::RETRY_DELAYS[$attempt++]);
    }

    if ($error !== '') {
      throw new RuntimeException(static::class . " request failed: {$error}");
    }
    if ($httpCode >= 400) {
      throw new RuntimeException(static::class . " returned error {$httpCode}: " . substr((string) $response, 0, 500));
    }

    $decoded = json_decode((string) $response, true);
    if (!is_array($decoded)) {
      throw new RuntimeException('Failed to decode ' . static::class . ' response: ' . json_last_error_msg());
    }

    return $decoded;
  }

  /**
   * Returns the shared curl handle, configured once to reuse the connection
   * @return CurlHandle the handle
   */
  private function getCurlHandle(): CurlHandle
  {
    $handleKey = md5($this->url . $this->apiSecret);
    if (isset(self::$curlHandles[$handleKey])) {
      return self::$curlHandles[$handleKey];
    }

    $curl = curl_init($this->url);
    curl_setopt($curl, CURLOPT_POST, true);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, 10);
    curl_setopt($curl, CURLOPT_TCP_KEEPALIVE, 1);
    curl_setopt($curl, CURLOPT_HTTPHEADER, array_merge(['Content-Type: application/json'], $this->getHeaders()));

    if ($this->useProxy() && defined('LOCAL_DEVELOPMENT')) {
      $proxyUrl = defined('LBWP_SQUID_PROXY_URL') ? LBWP_SQUID_PROXY_URL : 'http://194.182.165.126:3128';
      curl_setopt($curl, CURLOPT_PROXY, $proxyUrl);
      curl_setopt($curl, CURLOPT_PROXYUSERPWD, LBWP_SQUID_PROXY_AUTH);
    }

    self::$curlHandles[$handleKey] = $curl;
    return $curl;
  }
}
