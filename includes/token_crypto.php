<?php
declare(strict_types=1);

require_once __DIR__ . '/storage.php';

/**
 * Authenticated encryption (AES-256-GCM) for recoverable event QR access tokens.
 * The encryption key is kept strictly outside the database and repository
 * (via MEMORYWALL_TOKEN_ENCRYPTION_KEY, config/app.local.php, or private storage outside the web root).
 */

/**
 * Parses a 32-byte encryption key from 64-char hex, "base64:..." string, or raw 32 bytes.
 */
function mw_parse_token_encryption_key(string $rawKey): string
{
    $trimmed = trim($rawKey);
    if ($trimmed === '') {
        throw new RuntimeException('Token encryption key is empty.');
    }

    if (preg_match('/^[0-9a-fA-F]{64}$/', $trimmed) === 1) {
        $bin = hex2bin($trimmed);
        if (is_string($bin) && strlen($bin) === 32) {
            return $bin;
        }
    }

    if (str_starts_with($trimmed, 'base64:')) {
        $decoded = base64_decode(substr($trimmed, 7), true);
        if (is_string($decoded) && strlen($decoded) === 32) {
            return $decoded;
        }
        throw new RuntimeException('Invalid base64 token encryption key length.');
    }

    if (strlen($rawKey) === 32) {
        return $rawKey;
    }

    throw new RuntimeException('Token encryption key must be 32 bytes (64 hex characters or base64:...).');
}

/**
 * Resolves the 32-byte symmetric key used to protect stored event QR tokens.
 * Priority:
 *   1. Environment variable MEMORYWALL_TOKEN_ENCRYPTION_KEY
 *   2. config/app.local.php ['token_encryption_key']
 *   3. Private storage key file outside web root & repository (<private_root>/keys/token_encryption.key)
 */
function mw_get_token_encryption_key(): string
{
    static $cachedKey = null;
    $envVar = 'MEMORYWALL_TOKEN_ENCRYPTION_KEY';

    $envVal = getenv($envVar);
    if (is_string($envVal) && trim($envVal) !== '') {
        return mw_parse_token_encryption_key($envVal);
    }
    if (isset($_SERVER[$envVar]) && is_string($_SERVER[$envVar]) && trim($_SERVER[$envVar]) !== '') {
        return mw_parse_token_encryption_key($_SERVER[$envVar]);
    }

    if (is_string($cachedKey) && strlen($cachedKey) === 32) {
        return $cachedKey;
    }

    $localAppPath = __DIR__ . '/../config/app.local.php';
    if (is_file($localAppPath)) {
        $localCfg = require $localAppPath;
        if (is_array($localCfg) && !empty($localCfg['token_encryption_key']) && is_string($localCfg['token_encryption_key'])) {
            $cachedKey = mw_parse_token_encryption_key($localCfg['token_encryption_key']);
            return $cachedKey;
        }
    }

    $privateRoot = mw_resolve_private_storage_root();
    $keyDir = $privateRoot . '/keys';
    $keyFile = $keyDir . '/token_encryption.key';

    if (mw_has_unsafe_symlink($keyFile)) {
        throw new RuntimeException('Private token key path failed symlink validation.');
    }

    $osKeyDir = str_replace('/', DIRECTORY_SEPARATOR, $keyDir);
    $osKeyFile = str_replace('/', DIRECTORY_SEPARATOR, $keyFile);

    if (!is_dir($osKeyDir) && !@mkdir($osKeyDir, 0700, true) && !is_dir($osKeyDir)) {
        throw new RuntimeException('Unable to initialize private token key directory.');
    }

    if (is_file($osKeyFile)) {
        $stored = @file_get_contents($osKeyFile);
        if (!is_string($stored)) {
            throw new RuntimeException('Unable to read private token encryption key.');
        }
        $cachedKey = mw_parse_token_encryption_key($stored);
        return $cachedKey;
    }

    // Create key atomically on first use without overwriting if another request wins the race
    $newHexKey = bin2hex(random_bytes(32));
    $fp = @fopen($osKeyFile, 'xb');
    if ($fp !== false) {
        try {
            fwrite($fp, $newHexKey . "\n");
            fflush($fp);
        } finally {
            fclose($fp);
        }
        @chmod($osKeyFile, 0600);
        $cachedKey = mw_parse_token_encryption_key($newHexKey);
        return $cachedKey;
    }

    // Another process just created it; read back safely
    $stored = @file_get_contents($osKeyFile);
    if (!is_string($stored)) {
        throw new RuntimeException('Unable to load private token encryption key.');
    }
    $cachedKey = mw_parse_token_encryption_key($stored);
    return $cachedKey;
}

/**
 * Encrypts a raw 64-character hex QR access token using AES-256-GCM bound to its SHA-256 hash.
 */
function mw_encrypt_event_token(string $rawToken, string $expectedTokenHash, ?string $keyOverride = null): string
{
    $normToken = strtolower(trim($rawToken));
    $normHash = strtolower(trim($expectedTokenHash));

    if (preg_match('/^[0-9a-f]{64}$/', $normToken) !== 1 || preg_match('/^[0-9a-f]{64}$/', $normHash) !== 1) {
        throw new InvalidArgumentException('Invalid event token or hash format.');
    }
    if (!hash_equals($normHash, hash('sha256', $normToken))) {
        throw new InvalidArgumentException('Event token does not match its SHA-256 hash.');
    }

    $key = $keyOverride !== null ? mw_parse_token_encryption_key($keyOverride) : mw_get_token_encryption_key();
    $iv = random_bytes(12);
    $tag = '';
    $aad = 'mw:qr_token:' . $normHash;

    $ciphertext = openssl_encrypt($normToken, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new RuntimeException('Failed to encrypt event token.');
    }

    return 'v1:' . base64_encode($iv) . ':' . base64_encode($tag) . ':' . base64_encode($ciphertext);
}

/**
 * Decrypts and verifies an encrypted event QR token against its stored SHA-256 hash.
 */
function mw_decrypt_event_token(string $encryptedPayload, string $expectedTokenHash, ?string $keyOverride = null): string
{
    $normHash = strtolower(trim($expectedTokenHash));
    if (preg_match('/^[0-9a-f]{64}$/', $normHash) !== 1) {
        throw new InvalidArgumentException('Invalid expected event token hash.');
    }

    $parts = explode(':', trim($encryptedPayload), 4);
    if (count($parts) !== 4 || $parts[0] !== 'v1') {
        throw new RuntimeException('Unsupported encrypted token format.');
    }

    $iv = base64_decode($parts[1], true);
    $tag = base64_decode($parts[2], true);
    $ciphertext = base64_decode($parts[3], true);

    if (!is_string($iv) || strlen($iv) !== 12 || !is_string($tag) || strlen($tag) !== 16 || !is_string($ciphertext) || $ciphertext === '') {
        throw new RuntimeException('Malformed encrypted token payload.');
    }

    $key = $keyOverride !== null ? mw_parse_token_encryption_key($keyOverride) : mw_get_token_encryption_key();
    $aad = 'mw:qr_token:' . $normHash;

    $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    if (!is_string($plaintext) || preg_match('/^[0-9a-f]{64}$/', $plaintext) !== 1) {
        throw new RuntimeException('Encrypted event token authentication failed.');
    }

    if (!hash_equals($normHash, hash('sha256', $plaintext))) {
        throw new RuntimeException('Decrypted event token does not match stored hash.');
    }

    return $plaintext;
}
