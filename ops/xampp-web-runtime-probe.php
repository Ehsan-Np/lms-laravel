<?php
/**
 * Temporary local-only XAMPP web-SAPI probe.
 * Copy to the app's public/ directory for one request from localhost, then delete it.
 * Do not publish or commit a deployed copy.
 */
$remote = $_SERVER['REMOTE_ADDR'] ?? '';
if (! in_array($remote, ['127.0.0.1', '::1'], true)) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$requiredFunctions = [
    'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt',
    'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt',
    'sodium_crypto_secretbox',
];
$missing = array_values(array_filter($requiredFunctions, static fn (string $function): bool => ! function_exists($function)));
echo json_encode([
    'sapi' => PHP_SAPI,
    'php_version' => PHP_VERSION,
    'sodium_extension_loaded' => extension_loaded('sodium'),
    'sodium_version' => phpversion('sodium') ?: null,
    'required_sodium_functions_present' => $missing === [],
    'missing_sodium_functions' => $missing,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
