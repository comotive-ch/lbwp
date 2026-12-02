<?php
/**
 * Registers a Let's Encrypt http-01 challenge, called by nginx-ssl-certbot (Certbot::setupChallenge)
 */
define('CDN_TYPE', 'none');
define('DB_NAME', '');
define('SKIP_WP_STACK', true);
define('RUN_MINIMAL_STACK', true);
require_once '../../../../../wp-load.php';

if (!lbwpAcmeIsAuthorized()) {
  header('HTTP/1.1 403 Forbidden');
  echo 'key match error';
  exit;
}

$challenge = lbwpAcmeGetValidChallenge();
if ($challenge === null) {
  header('HTTP/1.1 400 Bad Request');
  echo 'invalid challenge';
  exit;
}

lbwpAcmeStoreChallenge($challenge);
exit;

/**
 * The key is bound to the called host, so a key seen for one host can't register challenges on another
 * @return bool true if the request is a POST signed with LBWP_ACME_SECRET for this host
 */
function lbwpAcmeIsAuthorized(): bool
{
  if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($_POST['key'] ?? null)) {
    return false;
  }
  if (!defined('LBWP_ACME_SECRET') || strlen(LBWP_ACME_SECRET) < 32) {
    return false;
  }

  return hash_equals(hash_hmac('sha256', strtolower(LBWP_HOST), LBWP_ACME_SECRET), $_POST['key']);
}

/**
 * Only accepts exactly what an http-01 challenge consists of, so nothing else can be served from the cache
 * @return array{domain: string, path: string, content: string}|null the challenge or null if malformed
 */
function lbwpAcmeGetValidChallenge(): ?array
{
  $domain = strtolower((string) ($_POST['domain'] ?? ''));
  $path = (string) ($_POST['path'] ?? '');
  $content = (string) ($_POST['content'] ?? '');

  $validDomain = preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $domain) === 1;
  $validPath = preg_match('#^/\.well-known/acme-challenge/([A-Za-z0-9_-]{16,128})$#', $path, $pathMatch) === 1;
  $validContent = preg_match('/^([A-Za-z0-9_-]{16,128})\.[A-Za-z0-9_-]{16,128}$/', $content, $contentMatch) === 1;

  if (!$validDomain || !$validPath || !$validContent || $pathMatch[1] !== $contentMatch[1]) {
    return null;
  }

  return ['domain' => $domain, 'path' => $path, 'content' => $content];
}

/**
 * Adds the challenge to the cache read by lbwpPrintAcmeChallenge, keeping only the most recent ones
 * @param array{domain: string, path: string, content: string} $challenge the validated challenge
 * @return void
 */
function lbwpAcmeStoreChallenge(array $challenge): void
{
  $challenges = wp_cache_get('letsEncryptAcmeChallenge', 'certbot');
  $challenges = is_array($challenges) ? $challenges : [];

  unset($challenges[$challenge['domain']]);
  $challenges[$challenge['domain']] = ['path' => $challenge['path'], 'content' => $challenge['content']];
  $challenges = array_slice($challenges, -50, null, true);

  wp_cache_set('letsEncryptAcmeChallenge', $challenges, 'certbot', 1800);
}
