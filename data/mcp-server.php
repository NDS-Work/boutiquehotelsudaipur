<?php

declare(strict_types=1);

$autoloadPath = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}
if (class_exists(\Dotenv\Dotenv::class)) {
    \Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
}

require_once __DIR__ . '/venues-admin.php';
require_once __DIR__ . '/blogs.php';

final class McpSiteServer {
    private const PROTOCOL_VERSION = '2025-11-25';
    private const SUPPORTED_PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
    private const TRUSTED_MCP_ORIGINS = ['https://chatgpt.com', 'https://chat.openai.com'];
    private const MAX_REQUEST_BYTES = 12582912;
    private const ACCESS_TOKEN_TTL = 3600;
    private const REFRESH_TOKEN_TTL = 2592000;
    private const AUTH_CODE_TTL = 300;
    private const IMAGE_MAX_BYTES = 8388608;
    private const IMAGE_MAX_DIMENSION = 12000;
    private const IMAGE_MAX_PIXELS = 40000000;
    private const CHUNK_TTL = 3600;
    private const CHUNK_SIZE = 65536;
    private const SCOPES = ['mcp:read', 'mcp:write', 'mcp:publish', 'mcp:upload'];

    private static ?PDO $db = null;
    private static array $access = [];

    public static function dispatch(): void {
        $route = (string) ($_GET['mcp_route'] ?? '');
        if ($route === '') {
            $path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/mcp', PHP_URL_PATH) ?: '/mcp');
            $route = $path === '/mcp' || $path === '/mcp.php' ? 'mcp' : '';
        }
        try {
            switch ($route) {
                case 'protected_resource':
                    self::sendJson(self::protectedResourceMetadata());
                    return;
                case 'authorization_server':
                    self::sendJson(self::authorizationServerMetadata());
                    return;
                case 'oauth_register':
                    self::registerClient();
                    return;
                case 'oauth_authorize':
                    self::authorizeClient();
                    return;
                case 'oauth_token':
                    self::issueToken();
                    return;
                case 'oauth_revoke':
                    self::revokeToken();
                    return;
                case 'mcp':
                    self::handleMcp();
                    return;
                default:
                    http_response_code(404);
                    self::sendJson(['error' => 'not_found', 'message' => 'Endpoint not found.']);
                    return;
            }
        } catch (Throwable $e) {
            error_log('MCP request failed: ' . get_class($e) . ': ' . $e->getMessage());
            if (!headers_sent()) {
                http_response_code(500);
                self::sendJson(['error' => 'internal_error', 'message' => 'The MCP request could not be completed.']);
            }
        }
    }

    private static function baseUrl(): string {
        $configured = getenv('MCP_BASE_URL');
        if ($configured === false || $configured === '') {
            $configured = $_ENV['MCP_BASE_URL'] ?? $_SERVER['MCP_BASE_URL'] ?? 'https://boutiquehotelsudaipur.com';
        }
        return rtrim((string) $configured, '/');
    }

    private static function origin(): string {
        $parts = parse_url(self::baseUrl());
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('MCP_BASE_URL must be an absolute URL.');
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    private static function mcpResource(): string {
        return self::baseUrl() . '/mcp';
    }

    private static function protectedResourceMetadata(): array {
        return [
            'resource' => self::mcpResource(),
            'authorization_servers' => [self::origin()],
            'scopes_supported' => self::SCOPES,
            'bearer_methods_supported' => ['header'],
        ];
    }

    private static function authorizationServerMetadata(): array {
        return [
            'issuer' => self::origin(),
            'authorization_endpoint' => self::baseUrl() . '/oauth/authorize',
            'token_endpoint' => self::baseUrl() . '/oauth/token',
            'registration_endpoint' => self::baseUrl() . '/oauth/register',
            'revocation_endpoint' => self::baseUrl() . '/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => self::SCOPES,
        ];
    }

    private static function sendJson(array $payload, ?int $status = null): void {
        if ($status !== null) {
            http_response_code($status);
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function requestJson(int $maxBytes = 65536): array {
        $body = file_get_contents('php://input');
        if ($body === false || strlen($body) > $maxBytes) {
            throw new InvalidArgumentException('Request body is missing or too large.');
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('A JSON object is required.');
        }
        return $decoded;
    }

    private static function requestForm(): array {
        $body = file_get_contents('php://input');
        if ($body === false || strlen($body) > 65536) {
            throw new InvalidArgumentException('Request body is missing or too large.');
        }
        $form = [];
        parse_str($body, $form);
        return $form;
    }

    private static function database(): PDO {
        if (self::$db instanceof PDO) {
            return self::$db;
        }

        $db = _getVenueSqliteDb();
        if (!$db instanceof PDO) {
            throw new RuntimeException('The site SQLite database is unavailable.');
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS mcp_oauth_clients (
                client_id TEXT PRIMARY KEY,
                client_name TEXT NOT NULL,
                redirect_uris_json TEXT NOT NULL,
                created_at INTEGER NOT NULL
            );
            CREATE TABLE IF NOT EXISTS mcp_oauth_codes (
                code_hash TEXT PRIMARY KEY,
                client_id TEXT NOT NULL,
                redirect_uri TEXT NOT NULL,
                code_challenge TEXT NOT NULL,
                scopes_json TEXT NOT NULL,
                resource TEXT NOT NULL,
                expires_at INTEGER NOT NULL,
                consumed_at INTEGER
            );
            CREATE TABLE IF NOT EXISTS mcp_oauth_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                family_id TEXT NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                token_type TEXT NOT NULL,
                client_id TEXT NOT NULL,
                scopes_json TEXT NOT NULL,
                expires_at INTEGER NOT NULL,
                revoked_at INTEGER,
                created_at INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_mcp_oauth_tokens_family ON mcp_oauth_tokens (family_id);
            CREATE TABLE IF NOT EXISTS mcp_idempotency (
                client_id TEXT NOT NULL,
                idempotency_key TEXT NOT NULL,
                request_hash TEXT NOT NULL,
                state TEXT NOT NULL,
                result_json TEXT,
                created_at INTEGER NOT NULL,
                PRIMARY KEY (client_id, idempotency_key)
            );
            CREATE TABLE IF NOT EXISTS mcp_rate_limits (
                bucket_hash TEXT NOT NULL,
                window_start INTEGER NOT NULL,
                request_count INTEGER NOT NULL,
                PRIMARY KEY (bucket_hash, window_start)
            );
        ");

        self::$db = $db;
        return $db;
    }

    private static function enforceRateLimit(string $route, int $limit, int $windowSeconds): bool {
        $now = time();
        $windowStart = intdiv($now, $windowSeconds) * $windowSeconds;
        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $bucketHash = hash('sha256', $route . "\0" . $remoteAddress);
        $db = self::database();
        $update = $db->prepare(
            'INSERT INTO mcp_rate_limits (bucket_hash, window_start, request_count) VALUES (?, ?, 1)
             ON CONFLICT (bucket_hash, window_start) DO UPDATE SET request_count = request_count + 1'
        );
        $update->execute([$bucketHash, $windowStart]);
        $count = $db->prepare('SELECT request_count FROM mcp_rate_limits WHERE bucket_hash = ? AND window_start = ?');
        $count->execute([$bucketHash, $windowStart]);
        if ((int) $count->fetchColumn() > $limit) {
            header('Retry-After: ' . max(1, $windowStart + $windowSeconds - $now));
            self::sendJson(['error' => 'rate_limit_exceeded', 'message' => 'Too many OAuth requests. Try again later.'], 429);
            return false;
        }
        if ($now % 100 === 0) {
            $db->prepare('DELETE FROM mcp_rate_limits WHERE window_start < ?')->execute([$now - 86400]);
        }
        return true;
    }

    private static function isHttpsRequest(): bool {
        return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    private static function requireHttps(): bool {
        if (self::isHttpsRequest() || getenv('APP_ENV') === 'local' || ($_ENV['APP_ENV'] ?? '') === 'local') {
            return true;
        }
        http_response_code(400);
        self::sendJson(['error' => 'https_required', 'message' => 'Connect to this MCP server over HTTPS.']);
        return false;
    }

    private static function validRedirectUri(string $uri): bool {
        if (strlen($uri) > 2048 || preg_match('/[\x00-\x20\x7f]/', $uri)) {
            return false;
        }
        $parts = parse_url($uri);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        if ($scheme === 'https') {
            return true;
        }
        if ($scheme !== 'http') {
            return false;
        }

        return in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }

    private static function registerClient(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !self::requireHttps()) {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                self::sendJson(['error' => 'method_not_allowed']);
            }
            return;
        }
        if (!self::enforceRateLimit('register', 30, 3600)) {
            return;
        }

        try {
            $body = self::requestJson();
            $redirectUris = $body['redirect_uris'] ?? null;
            if (!is_array($redirectUris) || count($redirectUris) < 1 || count($redirectUris) > 20) {
                throw new InvalidArgumentException('redirect_uris must contain between 1 and 20 URLs.');
            }
            foreach ($redirectUris as $uri) {
                if (!is_string($uri) || !self::validRedirectUri($uri)) {
                    throw new InvalidArgumentException('Every redirect URI must be HTTPS, or use a loopback HTTP address.');
                }
            }

            $grantTypes = $body['grant_types'] ?? ['authorization_code', 'refresh_token'];
            if (!is_array($grantTypes) || array_diff($grantTypes, ['authorization_code', 'refresh_token'])) {
                throw new InvalidArgumentException('Only authorization_code and refresh_token grants are supported.');
            }
            if (isset($body['token_endpoint_auth_method']) && $body['token_endpoint_auth_method'] !== 'none') {
                throw new InvalidArgumentException('This server supports public OAuth clients using PKCE.');
            }

            $clientId = bin2hex(random_bytes(16));
            $clientName = trim((string) ($body['client_name'] ?? $body['name'] ?? 'MCP Client'));
            if ($clientName === '' || strlen($clientName) > 100) {
                $clientName = 'MCP Client';
            }
            $stmt = self::database()->prepare(
                'INSERT INTO mcp_oauth_clients (client_id, client_name, redirect_uris_json, created_at) VALUES (?, ?, ?, ?)'
            );
            $stmt->execute([$clientId, $clientName, json_encode(array_values(array_unique($redirectUris))), time()]);

            self::sendJson([
                'client_id' => $clientId,
                'client_name' => $clientName,
                'redirect_uris' => array_values(array_unique($redirectUris)),
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
                'token_endpoint_auth_method' => 'none',
            ], 201);
        } catch (InvalidArgumentException $e) {
            self::sendJson(['error' => 'invalid_client_metadata', 'error_description' => $e->getMessage()], 400);
        }
    }

    private static function normalizeScopes(string $scope): array {
        $requested = array_values(array_unique(array_filter(preg_split('/\s+/', trim($scope)) ?: [])));
        if (!$requested) {
            return ['mcp:read'];
        }
        if (in_array('mcp:use', $requested, true)) {
            $requested = array_values(array_diff($requested, ['mcp:use']));
            $requested[] = 'mcp:read';
        }
        $requested = array_values(array_unique($requested));
        if (array_diff($requested, self::SCOPES)) {
            throw new InvalidArgumentException('The requested OAuth scope is not supported.');
        }
        if (in_array('mcp:publish', $requested, true) && !in_array('mcp:write', $requested, true)) {
            $requested[] = 'mcp:write';
        }
        if (!in_array('mcp:read', $requested, true)) {
            array_unshift($requested, 'mcp:read');
        }
        return $requested;
    }

    private static function client(string $clientId): ?array {
        $stmt = self::database()->prepare('SELECT * FROM mcp_oauth_clients WHERE client_id = ?');
        $stmt->execute([$clientId]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        return $client ?: null;
    }

    private static function authorizeClient(): void {
        require_once __DIR__ . '/../admin/auth.php';
        if (!self::requireHttps()) {
            return;
        }
        if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
            http_response_code(405);
            header('Allow: GET, POST');
            echo 'Method not allowed.';
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['resume'] ?? '') !== '1') {
            try {
                $clientId = (string) ($_GET['client_id'] ?? '');
                $client = self::client($clientId);
                $redirectUri = (string) ($_GET['redirect_uri'] ?? '');
                $redirects = $client ? json_decode((string) $client['redirect_uris_json'], true) : [];
                if (!$client || !is_array($redirects) || !in_array($redirectUri, $redirects, true)
                    || !self::validRedirectUri($redirectUri)) {
                    http_response_code(400);
                    echo 'Invalid OAuth client or redirect URI.';
                    return;
                }
                if (($_GET['response_type'] ?? '') !== 'code'
                    || ($_GET['code_challenge_method'] ?? '') !== 'S256'
                    || !preg_match('/^[A-Za-z0-9_-]{43}$/D', (string) ($_GET['code_challenge'] ?? ''))) {
                    http_response_code(400);
                    echo 'Authorization code flow with PKCE S256 is required.';
                    return;
                }
                $resource = (string) ($_GET['resource'] ?? self::mcpResource());
                if (!hash_equals(self::mcpResource(), $resource)) {
                    http_response_code(400);
                    echo 'The requested resource does not match this MCP server.';
                    return;
                }
                $scopes = self::normalizeScopes((string) ($_GET['scope'] ?? 'mcp:read'));
                $_SESSION['mcp_oauth_pending'] = [
                    'client_id' => $clientId,
                    'client_name' => (string) $client['client_name'],
                    'redirect_uri' => $redirectUri,
                    'code_challenge' => (string) $_GET['code_challenge'],
                    'scopes' => $scopes,
                    'resource' => $resource,
                    'state' => (string) ($_GET['state'] ?? ''),
                    'nonce' => bin2hex(random_bytes(24)),
                    'created_at' => time(),
                ];
            } catch (InvalidArgumentException $e) {
                http_response_code(400);
                echo htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
                return;
            }
        }

        if (!isLoggedIn()) {
            header('Location: /admin/login.php?return=oauth');
            exit;
        }

        $pending = $_SESSION['mcp_oauth_pending'] ?? null;
        if (!is_array($pending) || time() - (int) ($pending['created_at'] ?? 0) > self::AUTH_CODE_TTL) {
            unset($_SESSION['mcp_oauth_pending']);
            http_response_code(400);
            echo 'The authorization request expired. Reconnect from ChatGPT.';
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            verifyCsrf();
            if (!hash_equals((string) $pending['nonce'], (string) ($_POST['nonce'] ?? ''))) {
                http_response_code(400);
                echo 'Invalid authorization request.';
                return;
            }

            $redirectUri = (string) $pending['redirect_uri'];
            if (($_POST['decision'] ?? '') !== 'allow') {
                unset($_SESSION['mcp_oauth_pending']);
                self::redirectWithQuery($redirectUri, [
                    'error' => 'access_denied',
                    'state' => (string) $pending['state'],
                ]);
                return;
            }

            $requestedScopes = $pending['scopes'];
            $grantedScopes = array_values(array_unique(array_filter(
                (array) ($_POST['scopes'] ?? []),
                static fn($scope): bool => is_string($scope) && in_array($scope, $requestedScopes, true)
            )));
            if (in_array('mcp:publish', $grantedScopes, true) && !in_array('mcp:write', $grantedScopes, true)) {
                $grantedScopes = array_values(array_diff($grantedScopes, ['mcp:publish']));
            }
            if (!in_array('mcp:read', $grantedScopes, true)) {
                $grantedScopes = ['mcp:read'];
            }

            $code = bin2hex(random_bytes(32));
            $stmt = self::database()->prepare(
                'INSERT INTO mcp_oauth_codes (code_hash, client_id, redirect_uri, code_challenge, scopes_json, resource, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                hash('sha256', $code),
                $pending['client_id'],
                $redirectUri,
                $pending['code_challenge'],
                json_encode($grantedScopes),
                $pending['resource'],
                time() + self::AUTH_CODE_TTL,
            ]);
            unset($_SESSION['mcp_oauth_pending']);
            self::redirectWithQuery($redirectUri, [
                'code' => $code,
                'state' => (string) $pending['state'],
            ]);
            return;
        }

        self::renderConsent($pending);
    }

    private static function renderConsent(array $pending): void {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        $csrf = htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8');
        $nonce = htmlspecialchars((string) $pending['nonce'], ENT_QUOTES, 'UTF-8');
        $clientName = htmlspecialchars((string) $pending['client_name'], ENT_QUOTES, 'UTF-8');
        $requested = $pending['scopes'];
        $scopeLabels = [
            'mcp:read' => 'Read blogs, venues, locations, and categories',
            'mcp:write' => 'Create and edit blogs, venues, locations, and categories',
            'mcp:publish' => 'Publish blog posts',
            'mcp:upload' => 'Upload images to the site',
        ];
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
        echo '<title>Authorize MCP client</title><style>body{font:16px system-ui;background:#101411;color:#e5e9e5;margin:0;padding:24px}.card{max-width:560px;margin:8vh auto;background:#1a201b;padding:28px;border:1px solid #3b463c;border-radius:12px}h1{font-size:24px}li{margin:12px 0}.muted{color:#abb4ab}button{padding:12px 18px;border:0;border-radius:6px;cursor:pointer;font-weight:600}.allow{background:#9ebffe}.deny{background:#333;color:#fff}.actions{display:flex;gap:12px;justify-content:flex-end;margin-top:24px}</style>';
        echo '<main class="card"><h1>Connect ' . $clientName . '?</h1><p class="muted">Signed in as the site administrator. Choose the access this MCP client may use.</p>';
        echo '<form method="post" action="/oauth/authorize"><input type="hidden" name="csrf_token" value="' . $csrf . '"><input type="hidden" name="nonce" value="' . $nonce . '">';
        echo '<ul>';
        foreach ($requested as $scope) {
            $checked = $scope === 'mcp:read' ? ' checked required' : ' checked';
            echo '<li><label><input type="checkbox" name="scopes[]" value="' . htmlspecialchars($scope, ENT_QUOTES, 'UTF-8') . '"' . $checked . '> ' . htmlspecialchars($scopeLabels[$scope] ?? $scope, ENT_QUOTES, 'UTF-8') . '</label></li>';
        }
        echo '</ul><p class="muted">Read access is always included. You can choose a smaller set of permissions.</p>';
        echo '<div class="actions"><button class="deny" type="submit" name="decision" value="deny">Cancel</button><button class="allow" type="submit" name="decision" value="allow">Authorize</button></div></form></main></html>';
    }

    private static function redirectWithQuery(string $uri, array $query): void {
        $separator = strpos($uri, '?') === false ? '?' : '&';
        header('Location: ' . $uri . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    private static function issueToken(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !self::requireHttps()) {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                self::sendJson(['error' => 'method_not_allowed']);
            }
            return;
        }
        if (!self::enforceRateLimit('token', 60, 600)) {
            return;
        }

        try {
            $input = self::requestForm();
            $clientId = (string) ($input['client_id'] ?? '');
            $client = self::client($clientId);
            if (!$client) {
                self::sendJson(['error' => 'invalid_client'], 401);
                return;
            }

            if (($input['grant_type'] ?? '') === 'authorization_code') {
                self::exchangeCode($input, $clientId);
                return;
            }
            if (($input['grant_type'] ?? '') === 'refresh_token') {
                self::refreshTokens($input, $clientId);
                return;
            }
            self::sendJson(['error' => 'unsupported_grant_type'], 400);
        } catch (InvalidArgumentException $e) {
            self::sendJson(['error' => 'invalid_request', 'error_description' => $e->getMessage()], 400);
        }
    }

    private static function exchangeCode(array $input, string $clientId): void {
        $code = (string) ($input['code'] ?? '');
        $verifier = (string) ($input['code_verifier'] ?? '');
        $redirectUri = (string) ($input['redirect_uri'] ?? '');
        if ($code === '' || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)) {
            self::sendJson(['error' => 'invalid_grant'], 400);
            return;
        }
        $stmt = self::database()->prepare('SELECT * FROM mcp_oauth_codes WHERE code_hash = ?');
        $stmt->execute([hash('sha256', $code)]);
        $authorization = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$authorization || $authorization['consumed_at'] !== null
            || (int) $authorization['expires_at'] < time()
            || !hash_equals((string) $authorization['client_id'], $clientId)
            || !hash_equals((string) $authorization['redirect_uri'], $redirectUri)) {
            self::sendJson(['error' => 'invalid_grant'], 400);
            return;
        }
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (!hash_equals((string) $authorization['code_challenge'], $challenge)) {
            self::sendJson(['error' => 'invalid_grant'], 400);
            return;
        }
        if (isset($input['resource']) && !hash_equals((string) $authorization['resource'], (string) $input['resource'])) {
            self::sendJson(['error' => 'invalid_target'], 400);
            return;
        }

        $db = self::database();
        $db->beginTransaction();
        try {
            $consume = $db->prepare('UPDATE mcp_oauth_codes SET consumed_at = ? WHERE code_hash = ? AND consumed_at IS NULL');
            $consume->execute([time(), hash('sha256', $code)]);
            if ($consume->rowCount() !== 1) {
                throw new RuntimeException('Authorization code was already consumed.');
            }
            $familyId = bin2hex(random_bytes(16));
            $result = self::createTokenPair(
                $familyId,
                $clientId,
                json_decode((string) $authorization['scopes_json'], true) ?: ['mcp:read']
            );
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        self::sendJson($result);
    }

    private static function refreshTokens(array $input, string $clientId): void {
        $refreshToken = (string) ($input['refresh_token'] ?? '');
        if ($refreshToken === '') {
            self::sendJson(['error' => 'invalid_grant'], 400);
            return;
        }

        $db = self::database();
        $stmt = $db->prepare('SELECT * FROM mcp_oauth_tokens WHERE token_hash = ? AND token_type = ?');
        $stmt->execute([hash('sha256', $refreshToken), 'refresh']);
        $oldToken = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$oldToken || !hash_equals((string) $oldToken['client_id'], $clientId)) {
            self::sendJson(['error' => 'invalid_grant'], 400);
            return;
        }
        if ($oldToken['revoked_at'] !== null) {
            self::revokeFamily((string) $oldToken['family_id']);
            self::sendJson(['error' => 'invalid_grant', 'error_description' => 'Refresh token reuse revoked this connection.'], 400);
            return;
        }
        if ((int) $oldToken['expires_at'] < time()) {
            self::sendJson(['error' => 'invalid_grant'], 400);
            return;
        }

        $db->beginTransaction();
        try {
            $revoke = $db->prepare('UPDATE mcp_oauth_tokens SET revoked_at = ? WHERE token_hash = ? AND revoked_at IS NULL');
            $revoke->execute([time(), hash('sha256', $refreshToken)]);
            if ($revoke->rowCount() !== 1) {
                throw new RuntimeException('Refresh token was already used.');
            }
            $result = self::createTokenPair(
                (string) $oldToken['family_id'],
                $clientId,
                json_decode((string) $oldToken['scopes_json'], true) ?: ['mcp:read']
            );
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        self::sendJson($result);
    }

    private static function createTokenPair(string $familyId, string $clientId, array $scopes): array {
        $db = self::database();
        $now = time();
        $accessToken = 'bh_at_' . bin2hex(random_bytes(32));
        $refreshToken = 'bh_rt_' . bin2hex(random_bytes(32));
        $scopeJson = json_encode(array_values($scopes));
        $stmt = $db->prepare(
            'INSERT INTO mcp_oauth_tokens (family_id, token_hash, token_type, client_id, scopes_json, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$familyId, hash('sha256', $accessToken), 'access', $clientId, $scopeJson, $now + self::ACCESS_TOKEN_TTL, $now]);
        $stmt->execute([$familyId, hash('sha256', $refreshToken), 'refresh', $clientId, $scopeJson, $now + self::REFRESH_TOKEN_TTL, $now]);

        return [
            'access_token' => $accessToken,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TOKEN_TTL,
            'refresh_token' => $refreshToken,
            'scope' => implode(' ', $scopes),
        ];
    }

    private static function revokeFamily(string $familyId): void {
        $stmt = self::database()->prepare('UPDATE mcp_oauth_tokens SET revoked_at = ? WHERE family_id = ? AND revoked_at IS NULL');
        $stmt->execute([time(), $familyId]);
    }

    private static function revokeToken(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !self::requireHttps()) {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                self::sendJson(['error' => 'method_not_allowed']);
            }
            return;
        }
        try {
            $input = self::requestForm();
        } catch (InvalidArgumentException $e) {
            self::sendJson(['error' => 'invalid_request'], 400);
            return;
        }
        $token = (string) ($input['token'] ?? '');
        if ($token !== '') {
            $stmt = self::database()->prepare('SELECT family_id FROM mcp_oauth_tokens WHERE token_hash = ?');
            $stmt->execute([hash('sha256', $token)]);
            $family = $stmt->fetchColumn();
            if (is_string($family) && $family !== '') {
                self::revokeFamily($family);
            }
        }
        self::sendJson([], 200);
    }

    private static function handleMcp(): void {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            self::sendJson(['message' => 'This endpoint accepts MCP POST requests.']);
            return;
        }
        if (!self::requireHttps()) {
            return;
        }
        if (!self::validRequestOrigin()) {
            http_response_code(403);
            self::sendJson(['error' => 'origin_not_allowed']);
            return;
        }

        $authorization = self::authenticateBearer();
        if ($authorization === null) {
            http_response_code(401);
            header('WWW-Authenticate: Bearer resource_metadata="' . self::baseUrl() . '/.well-known/oauth-protected-resource/mcp", scope="mcp:read"');
            self::sendJson(['error' => 'unauthorized', 'message' => 'Reconnect this MCP client to authorize access.']);
            return;
        }

        $body = file_get_contents('php://input');
        if ($body === false || strlen($body) > self::MAX_REQUEST_BYTES) {
            http_response_code(413);
            self::sendJson(['error' => 'request_too_large', 'message' => 'Use chunked image upload for large files.']);
            return;
        }
        $request = json_decode($body);
        if (!$request instanceof stdClass || ($request->jsonrpc ?? null) !== '2.0' || !is_string($request->method ?? null)) {
            self::jsonRpcError(null, -32600, 'A JSON-RPC 2.0 request is required.');
            return;
        }
        $hasId = property_exists($request, 'id');
        if ($hasId && !is_string($request->id) && !is_int($request->id)) {
            self::jsonRpcError(null, -32600, 'The request ID must be a string or integer.');
            return;
        }
        if (!$hasId) {
            if (in_array($request->method, ['notifications/initialized', 'notifications/cancelled'], true)) {
                http_response_code(202);
                return;
            }
            http_response_code(400);
            self::sendJson(['error' => 'invalid_notification']);
            return;
        }
        if (isset($request->params) && !$request->params instanceof stdClass) {
            self::jsonRpcError($request->id, -32602, 'Request parameters must be an object.');
            return;
        }

        $params = $request->params ?? new stdClass();
        try {
            switch ($request->method) {
                case 'initialize':
                    if (!is_string($params->protocolVersion ?? null)) {
                        throw new InvalidArgumentException('initialize requires protocolVersion.');
                    }
                    $result = [
                        'protocolVersion' => in_array($params->protocolVersion, self::SUPPORTED_PROTOCOL_VERSIONS, true)
                            ? $params->protocolVersion
                            : self::PROTOCOL_VERSION,
                        'capabilities' => ['tools' => ['listChanged' => false]],
                        'serverInfo' => ['name' => 'Boutique Hotels Udaipur MCP', 'version' => '1.0.0'],
                    ];
                    break;
                case 'ping':
                    $result = new stdClass();
                    break;
                case 'tools/list':
                    $result = ['tools' => self::listTools($authorization['scopes'])];
                    break;
                case 'tools/call':
                    $result = self::callTool($params, $authorization);
                    break;
                default:
                    self::jsonRpcError($request->id, -32601, 'Method not supported.');
                    return;
            }
            self::jsonRpcResult($request->id, $result);
        } catch (InvalidArgumentException $e) {
            self::jsonRpcError($request->id, -32602, $e->getMessage());
        } catch (Throwable $e) {
            error_log('MCP tool request failed: ' . get_class($e) . ': ' . $e->getMessage());
            self::jsonRpcError($request->id, -32603, 'The MCP request could not be completed.');
        }
    }

    private static function validRequestOrigin(): bool {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            return true;
        }
        $origin = rtrim($origin, '/');
        return hash_equals(self::origin(), $origin) || in_array($origin, self::TRUSTED_MCP_ORIGINS, true);
    }

    private static function authenticateBearer(): ?array {
        $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (!preg_match('/^Bearer\s+([A-Za-z0-9_-]+)$/i', trim($header), $match)) {
            return null;
        }
        $stmt = self::database()->prepare(
            'SELECT * FROM mcp_oauth_tokens WHERE token_hash = ? AND token_type = ? AND revoked_at IS NULL AND expires_at >= ?'
        );
        $stmt->execute([hash('sha256', $match[1]), 'access', time()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $scopes = json_decode((string) $row['scopes_json'], true);
        if (!is_array($scopes)) {
            return null;
        }
        self::$access = ['client_id' => (string) $row['client_id'], 'scopes' => $scopes];
        return self::$access;
    }

    private static function jsonRpcResult($id, $result): void {
        self::sendJson(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private static function jsonRpcError($id, int $code, string $message): void {
        self::sendJson(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    private static function requireScope(array $scopes, string $scope): void {
        if (!in_array($scope, $scopes, true)) {
            throw new RuntimeException('This MCP connection lacks the required ' . $scope . ' permission.');
        }
    }

    private static function listTools(array $scopes): array {
        $visible = [];
        foreach (self::toolRegistry() as $name => $definition) {
            if (!in_array($definition['scope'], $scopes, true)) {
                continue;
            }
            $visible[] = [
                'name' => $name,
                'description' => $definition['description'],
                'inputSchema' => $definition['inputSchema'],
                'annotations' => [
                    'readOnlyHint' => empty($definition['mutating']),
                    'destructiveHint' => false,
                    'idempotentHint' => !empty($definition['idempotent']),
                    'openWorldHint' => !empty($definition['mutating']),
                ],
            ] + (!empty($definition['_meta']) ? ['_meta' => $definition['_meta']] : []);
        }
        return $visible;
    }

    private static function callTool(stdClass $params, array $authorization): array {
        $name = $params->name ?? null;
        if (!is_string($name) || $name === '') {
            throw new InvalidArgumentException('tools/call requires a tool name.');
        }
        foreach (array_keys(get_object_vars($params)) as $key) {
            if (!in_array($key, ['name', 'arguments', '_meta'], true)) {
                throw new InvalidArgumentException('Unsupported tools/call parameter.');
            }
        }
        $registry = self::toolRegistry();
        if (!isset($registry[$name])) {
            throw new InvalidArgumentException('Unknown MCP tool.');
        }
        $definition = $registry[$name];
        $arguments = $params->arguments ?? new stdClass();
        if (!$arguments instanceof stdClass) {
            throw new InvalidArgumentException('Tool arguments must be an object.');
        }
        $args = json_decode(json_encode($arguments), true);
        if (!is_array($args)) {
            throw new InvalidArgumentException('Tool arguments must be an object.');
        }
        self::validateArguments($args, $definition['inputSchema']);

        try {
            self::requireScope($authorization['scopes'], $definition['scope']);
            if (!empty($definition['requires_idempotency'])) {
                $data = self::runIdempotent($name, $args, $authorization['client_id'], $definition['handler']);
            } else {
                $data = call_user_func($definition['handler'], $args, $authorization);
            }
            return self::toolResult($data, false);
        } catch (Throwable $e) {
            return self::toolResult([
                'error' => 'tool_error',
                'message' => $e instanceof InvalidArgumentException || $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'The requested operation could not be completed.',
            ], true);
        }
    }

    private static function toolResult(array $data, bool $isError): array {
        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
            ]],
            'structuredContent' => (object) $data,
            'isError' => $isError,
        ];
    }

    private static function validateArguments(array $args, array $schema): void {
        $properties = (array) ($schema['properties'] ?? []);
        foreach (($schema['required'] ?? []) as $required) {
            if (!array_key_exists($required, $args)) {
                throw new InvalidArgumentException('Missing required argument: ' . $required);
            }
        }
        if (($schema['additionalProperties'] ?? true) === false) {
            foreach (array_keys($args) as $key) {
                if (!array_key_exists($key, $properties)) {
                    throw new InvalidArgumentException('Unsupported tool argument: ' . $key);
                }
            }
        }
        foreach ($args as $key => $value) {
            if (!isset($properties[$key])) {
                continue;
            }
            self::validateValue($key, $value, $properties[$key]);
        }
    }

    private static function validateValue(string $key, $value, array $definition): void {
        $type = $definition['type'] ?? null;
        $valid = match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && !array_is_list($value),
            default => true,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Argument "' . $key . '" must be ' . $type . '.');
        }
        if (is_string($value)) {
            if (isset($definition['maxLength']) && strlen($value) > $definition['maxLength']) {
                throw new InvalidArgumentException('Argument "' . $key . '" is too long.');
            }
            if (isset($definition['minLength']) && strlen($value) < $definition['minLength']) {
                throw new InvalidArgumentException('Argument "' . $key . '" is too short.');
            }
        }
        if (is_int($value) || is_float($value)) {
            if (isset($definition['minimum']) && $value < $definition['minimum']) {
                throw new InvalidArgumentException('Argument "' . $key . '" is below its minimum.');
            }
            if (isset($definition['maximum']) && $value > $definition['maximum']) {
                throw new InvalidArgumentException('Argument "' . $key . '" is above its maximum.');
            }
        }
        if (isset($definition['enum']) && !in_array($value, $definition['enum'], true)) {
            throw new InvalidArgumentException('Argument "' . $key . '" has an unsupported value.');
        }
        if (is_array($value) && isset($definition['items'])) {
            if (isset($definition['maxItems']) && count($value) > $definition['maxItems']) {
                throw new InvalidArgumentException('Argument "' . $key . '" contains too many items.');
            }
            foreach ($value as $item) {
                self::validateValue($key . '[]', $item, $definition['items']);
            }
        }
        if (is_array($value) && isset($definition['properties'])) {
            self::validateArguments($value, $definition);
        }
    }

    private static function runIdempotent(string $tool, array $args, string $clientId, callable $handler): array {
        $key = (string) ($args['idempotency_key'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $key)) {
            throw new InvalidArgumentException('idempotency_key must be 8–128 letters, digits, or . _ : - characters.');
        }
        unset($args['idempotency_key']);
        $canonical = self::canonicalize([$tool, $args]);
        $requestHash = hash('sha256', json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        $db = self::database();
        $db->beginTransaction();
        try {
            $insert = $db->prepare(
                'INSERT OR IGNORE INTO mcp_idempotency (client_id, idempotency_key, request_hash, state, created_at) VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([$clientId, $key, $requestHash, 'pending', time()]);
            if ($insert->rowCount() === 0) {
                $lookup = $db->prepare('SELECT * FROM mcp_idempotency WHERE client_id = ? AND idempotency_key = ?');
                $lookup->execute([$clientId, $key]);
                $existing = $lookup->fetch(PDO::FETCH_ASSOC);
                if (!$existing || !hash_equals((string) $existing['request_hash'], $requestHash)) {
                    throw new InvalidArgumentException('This idempotency_key was already used for a different request.');
                }
                if ($existing['state'] !== 'complete' || !is_string($existing['result_json'])) {
                    throw new RuntimeException('The previous request may have completed. Read the record before retrying.');
                }
                $saved = json_decode($existing['result_json'], true);
                if (!is_array($saved)) {
                    throw new RuntimeException('The saved retry result is invalid. Read the record before retrying.');
                }
                $db->commit();
                if (!empty($saved['is_error'])) {
                    throw new RuntimeException((string) ($saved['message'] ?? 'The prior request failed.'));
                }
                return $saved['data'] ?? [];
            }
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        try {
            $data = call_user_func($handler, $args, self::$access);
            $saved = ['is_error' => false, 'data' => $data];
        } catch (Throwable $e) {
            $data = [];
            $saved = [
                'is_error' => true,
                'message' => $e instanceof InvalidArgumentException || $e instanceof RuntimeException
                    ? $e->getMessage()
                    : 'The requested operation could not be completed.',
            ];
        }
        $update = $db->prepare(
            'UPDATE mcp_idempotency SET state = ?, result_json = ? WHERE client_id = ? AND idempotency_key = ?'
        );
        $update->execute(['complete', json_encode($saved, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), $clientId, $key]);
        if (!empty($saved['is_error'])) {
            throw new RuntimeException((string) $saved['message']);
        }
        return $data;
    }

    private static function canonicalize($value) {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }
        return $value;
    }

    private static function toolRegistry(): array {
        $string = static fn(string $description, int $maxLength = 5000): array => [
            'type' => 'string', 'description' => $description, 'maxLength' => $maxLength,
        ];
        $integer = static fn(string $description, int $minimum = 0, int $maximum = 100000000): array => [
            'type' => 'integer', 'description' => $description, 'minimum' => $minimum, 'maximum' => $maximum,
        ];
        $boolean = static fn(string $description): array => ['type' => 'boolean', 'description' => $description];
        $array = static fn(string $description, array $items, int $max = 100): array => [
            'type' => 'array', 'description' => $description, 'items' => $items, 'maxItems' => $max,
        ];
        $object = static fn(string $description, array $properties, array $required = []): array => [
            'type' => 'object', 'description' => $description, 'properties' => (object) $properties,
            'required' => $required, 'additionalProperties' => false,
        ];
        $entry = static function (string $description, string $scope, array $properties, array $required, callable $handler, bool $write = false, bool $idempotent = false, bool $needsKey = false, ?array $meta = null) use ($object): array {
            $definition = [
                'description' => $description,
                'scope' => $scope,
                'inputSchema' => $object('Tool arguments.', $properties, $required),
                'handler' => $handler,
                'mutating' => $write,
                'idempotent' => $idempotent,
                'requires_idempotency' => $needsKey,
            ];
            if ($meta !== null) {
                $definition['_meta'] = $meta;
            }
            return $definition;
        };

        $limit = $integer('Maximum results to return.', 1, 50);
        $offset = $integer('Number of results to skip.', 0, 100000);
        $key = $string('Unique retry key for this write; reuse only for an identical request.', 128);
        $imageItem = $object('Gallery image URL, caption, and optional featured flag.', [
            'url' => $string('Public image URL or site-relative path.', 2048),
            'caption' => $string('Optional gallery caption.', 500),
            'featured' => $boolean('Make this the primary gallery image.'),
        ], ['url']);
        $collectionItem = $object('Collection link and position.', [
            'id' => $integer('Collection ID.', 1),
            'position' => $integer('Collection-specific display order; use 1 for first, 0 for default.', 0, 100000),
        ], ['id']);

        return [
            'list_venues' => $entry('Search and list active property records.', 'mcp:read', [
                'search' => $string('Optional name or text search.', 200),
                'locality' => $string('Optional exact locality filter.', 200),
                'active_only' => $boolean('Return only active venues. Defaults to true.'),
                'limit' => $limit, 'offset' => $offset,
            ], [], [self::class, 'toolListVenues']),
            'get_venue' => $entry('Get a venue and its current images, categories, and collection links by slug or ID.', 'mcp:read', [
                'identifier' => $string('Venue slug or numeric ID.', 200),
            ], ['identifier'], [self::class, 'toolGetVenue']),
            'create_venue' => $entry('Create a venue listing. Set all required public details and optional taxonomy/image links.', 'mcp:write', self::venueProperties($string, $integer, $boolean, $array, $imageItem, $collectionItem, $key), ['name', 'locality', 'idempotency_key'], [self::class, 'toolCreateVenue'], true, true, true),
            'update_venue' => $entry('Update selected fields of an existing venue by slug or ID. Omitted fields are preserved.', 'mcp:write', array_merge(['identifier' => $string('Venue slug or numeric ID.', 200)], self::venueProperties($string, $integer, $boolean, $array, $imageItem, $collectionItem, $key)), ['identifier', 'idempotency_key'], [self::class, 'toolUpdateVenue'], true, true, true),
            'list_locations' => $entry('List the localities currently assigned to venues and their venue counts.', 'mcp:read', [
                'search' => $string('Optional locality name filter.', 200),
            ], [], [self::class, 'toolListLocations']),
            'rename_location' => $entry('Rename a locality across all venues currently using it. Supply the listed expected_count to guard against stale changes.', 'mcp:write', [
                'name' => $string('Current exact locality name.', 200),
                'new_name' => $string('New locality name.', 200),
                'expected_count' => $integer('Venue count returned by list_locations.', 1, 100000),
                'idempotency_key' => $key,
            ], ['name', 'new_name', 'expected_count', 'idempotency_key'], [self::class, 'toolRenameLocation'], true, true, true),
            'list_collections' => $entry('List venue collections and associated property counts.', 'mcp:read', [], [], [self::class, 'toolListCollections']),
            'save_collection' => $entry('Create or rename a venue collection. Existing venue associations are preserved.', 'mcp:write', [
                'id' => $integer('Existing collection ID; omit to create.', 1),
                'name' => $string('Collection display name.', 200),
                'idempotency_key' => $key,
            ], ['name', 'idempotency_key'], [self::class, 'toolSaveCollection'], true, true, true),
            'list_attractions' => $entry('List attractions and their associated venue counts.', 'mcp:read', [], [], [self::class, 'toolListAttractions']),
            'save_attraction' => $entry('Create or rename an attraction. Existing venue associations are preserved.', 'mcp:write', [
                'id' => $integer('Existing attraction ID; omit to create.', 1),
                'name' => $string('Attraction display name.', 200),
                'idempotency_key' => $key,
            ], ['name', 'idempotency_key'], [self::class, 'toolSaveAttraction'], true, true, true),
            'list_amenities' => $entry('List amenities and their current active status.', 'mcp:read', [], [], [self::class, 'toolListAmenities']),
            'save_amenity' => $entry('Create or update an amenity used by venue filters.', 'mcp:write', [
                'id' => $integer('Existing amenity ID; omit to create.', 1),
                'name' => $string('Amenity display name.', 200),
                'active' => $boolean('Whether the amenity is available in public filters.'),
                'idempotency_key' => $key,
            ], ['name', 'idempotency_key'], [self::class, 'toolSaveAmenity'], true, true, true),
            'list_blog_categories' => $entry('List blog categories.', 'mcp:read', [], [], [self::class, 'toolListBlogCategories']),
            'save_blog_category' => $entry('Create or update a blog category.', 'mcp:write', [
                'id' => $integer('Existing category ID; omit to create.', 1),
                'name' => $string('Category name.', 200),
                'slug' => $string('Optional URL slug.', 200),
                'description' => $string('Category description.', 2000),
                'meta_title' => $string('SEO title.', 200),
                'meta_description' => $string('SEO description.', 500),
                'canonical_url' => $string('Canonical URL.', 2048),
                'sort_order' => $integer('Category order.', 0, 100000),
                'idempotency_key' => $key,
            ], ['name', 'idempotency_key'], [self::class, 'toolSaveBlogCategory'], true, true, true),
            'list_blogs' => $entry('List blog posts and drafts with pagination and optional search/category/status filters.', 'mcp:read', [
                'search' => $string('Optional title, content, or tag search.', 200),
                'category_id' => $integer('Optional category ID.', 1),
                'status' => ['type' => 'string', 'enum' => ['published', 'draft'], 'description' => 'Optional status filter.'],
                'limit' => $limit, 'offset' => $offset,
            ], [], [self::class, 'toolListBlogs']),
            'get_blog' => $entry('Get a blog post or draft by ID or slug, including body and SEO fields.', 'mcp:read', [
                'identifier' => $string('Blog ID or slug.', 200),
            ], ['identifier'], [self::class, 'toolGetBlog']),
            'create_blog' => $entry('Create a blog post. New posts default to draft; publishing requires the separate publish permission.', 'mcp:write', self::blogProperties($string, $integer, $key), ['title', 'content', 'idempotency_key'], [self::class, 'toolCreateBlog'], true, true, true),
            'update_blog' => $entry('Update selected blog fields. Use expected_updated_at from get_blog to prevent overwriting newer edits.', 'mcp:write', array_merge([
                'identifier' => $string('Blog ID or slug.', 200),
                'expected_updated_at' => $string('Current updated_at value returned by get_blog.', 40),
            ], self::blogProperties($string, $integer, $key)), ['identifier', 'expected_updated_at', 'idempotency_key'], [self::class, 'toolUpdateBlog'], true, true, true),
            'upload_image' => $entry('Upload a validated image from a ChatGPT attachment or base64. Returns a public site URL for use in blog bodies, featured images, or venue galleries.', 'mcp:upload', [
                'target' => ['type' => 'string', 'enum' => ['blog', 'venue'], 'description' => 'Choose the blog or venue upload directory.'],
                'file' => $object('ChatGPT-provided temporary file reference.', [
                    'download_url' => $string('Temporary HTTPS download URL.', 2048),
                    'file_id' => $string('Provider file identifier.', 300),
                    'mime_type' => $string('Expected MIME type.', 100),
                    'file_name' => $string('Original filename.', 255),
                ], ['download_url']),
                'image_base64' => $string('Raw base64 or data URI image bytes.', 12000000),
                'filename' => $string('Preferred filename; the server determines the extension from the image bytes.', 255),
                'alt_text' => $string('Alternative text for accessibility.', 500),
                'idempotency_key' => $key,
            ], ['target', 'idempotency_key'], [self::class, 'toolUploadImage'], true, true, true, ['openai/fileParams' => ['file']]),
            'upload_image_chunk' => $entry('Upload one base64 chunk for a large image. Chunks are bound to this OAuth client and expire after one hour.', 'mcp:upload', [
                'upload_id' => $string('Client-chosen unique ID for this image upload.', 80),
                'target' => ['type' => 'string', 'enum' => ['blog', 'venue'], 'description' => 'Upload destination.'],
                'chunk_index' => $integer('Zero-based chunk index.', 0, 199),
                'total_chunks' => $integer('Fixed total number of chunks.', 1, 200),
                'chunk_data' => $string('Base64 slice, maximum 64 KB.', self::CHUNK_SIZE),
                'filename' => $string('Original filename; must remain the same for the upload.', 255),
                'alt_text' => $string('Alternative text; must remain the same for the upload.', 500),
            ], ['upload_id', 'target', 'chunk_index', 'total_chunks', 'chunk_data'], [self::class, 'toolUploadImageChunk'], true, true),
            'get_image_upload_status' => $entry('Inspect received chunks or recover the result of a completed image upload.', 'mcp:upload', [
                'upload_id' => $string('Upload session ID.', 80),
            ], ['upload_id'], [self::class, 'toolImageUploadStatus']),
        ];
    }

    private static function venueProperties(callable $string, callable $integer, callable $boolean, callable $array, array $imageItem, array $collectionItem, array $key): array {
        return [
            'name' => $string('Property display name.', 255),
            'slug' => $string('URL slug; generated from the name if omitted.', 255),
            'locality' => $string('Venue locality label.', 200),
            'city_name' => $string('City.', 100),
            'state_name' => $string('State or region.', 100),
            'country_code' => $string('Two-letter country code.', 2),
            'latitude' => ['type' => 'number', 'description' => 'Latitude.', 'minimum' => -90, 'maximum' => 90],
            'longitude' => ['type' => 'number', 'description' => 'Longitude.', 'minimum' => -180, 'maximum' => 180],
            'distance_text' => $string('Distance or location summary.', 500),
            'website_url' => $string('Property website or booking URL.', 2048),
            'description' => $string('Venue description.', 20000),
            'star_rating' => $string('Display star rating.', 50),
            'google_rating' => ['type' => 'number', 'description' => 'Google rating from 0 to 5.', 'minimum' => 0, 'maximum' => 5],
            'google_user_ratings_total' => $integer('Number of Google ratings.', 0, 100000000),
            'base_price' => $integer('Base stay price.', 0, 100000000),
            'taxes' => $integer('Tax amount.', 0, 100000000),
            'discounted_price' => $integer('Discounted stay price.', 0, 100000000),
            'discount_percentage' => $integer('Discount percentage.', 0, 100),
            'reward_points' => $integer('Reward points.', 0, 100000000),
            'is_per_night' => $boolean('Whether the displayed price is per night.'),
            'dnd_status' => $boolean('Whether this venue is unavailable.'),
            'highlighted' => $boolean('Whether the property is featured site-wide.'),
            'price_per_plate' => $integer('Wedding/event price per plate.', 0, 100000000),
            'package_cost' => $string('Package price display.', 200),
            'capacity_min' => $integer('Minimum guest capacity.', 0, 100000),
            'capacity_max' => $integer('Maximum guest capacity.', 0, 100000),
            'rooms' => $integer('Room count.', 0, 100000),
            'acres' => ['type' => 'number', 'description' => 'Property area in acres.', 'minimum' => 0, 'maximum' => 100000],
            'price_range_id' => $integer('Price-range option ID.', 0, 100),
            'capacity_category_id' => $integer('Capacity-category option ID.', 0, 100),
            'venue_type_ids' => $array('Venue type option IDs.', ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 20),
            'amenity_ids' => $array('Amenity IDs.', ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000], 100),
            'attraction_ids' => $array('Attraction IDs.', ['type' => 'integer', 'minimum' => 1, 'maximum' => 100000], 100),
            'collections' => $array('Collection links and collection-specific order.', $collectionItem, 100),
            'custom_amenities' => $string('Additional amenities, one per line.', 5000),
            'images' => $array('Replace the gallery with these images. Upload images first or provide public image URLs.', $imageItem, 30),
            'idempotency_key' => $key,
        ];
    }

    private static function blogProperties(callable $string, callable $integer, array $key): array {
        return [
            'category_id' => $integer('Blog category ID.', 0, 100000),
            'title' => $string('Blog post title.', 255),
            'slug' => $string('URL slug; generated from title if omitted.', 255),
            'excerpt' => $string('Short summary.', 5000),
            'content' => $string('Blog body HTML. Script, style, form, iframe, and unsafe image URLs are removed.', 500000),
            'featured_image' => $string('Site image URL; normally returned by upload_image.', 2048),
            'author' => $string('Display author name.', 200),
            'tags' => $string('Comma-separated tags.', 2000),
            'status' => ['type' => 'string', 'enum' => ['draft', 'published'], 'description' => 'New posts default to draft. Publishing requires mcp:publish.'],
            'meta_title' => $string('SEO title.', 255),
            'meta_description' => $string('SEO description.', 1000),
            'meta_keywords' => $string('SEO keywords.', 1000),
            'canonical_url' => $string('Canonical URL.', 2048),
            'og_image' => $string('Open Graph image URL.', 2048),
            'schema_faq_json' => $string('FAQ schema JSON.', 20000),
            'published_at' => $string('Publication datetime in YYYY-MM-DD HH:MM:SS format.', 40),
            'idempotency_key' => $key,
        ];
    }

    public static function toolListVenues(array $args): array {
        $search = trim((string) ($args['search'] ?? ''));
        $locality = trim((string) ($args['locality'] ?? ''));
        $activeOnly = !array_key_exists('active_only', $args) || $args['active_only'] === true;
        $venues = filterVenues('all', 'all', 'all', 'all', $search, $activeOnly, []);
        if ($locality !== '') {
            $venues = array_values(array_filter($venues, static fn(array $venue): bool =>
                strcasecmp((string) ($venue['localityName'] ?? ''), $locality) === 0
            ));
        }
        $limit = (int) ($args['limit'] ?? 20);
        $offset = (int) ($args['offset'] ?? 0);
        $total = count($venues);
        $items = array_slice($venues, $offset, $limit);
        $items = array_map(static fn(array $venue): array => [
            'id' => (int) $venue['id'],
            'name' => (string) $venue['name'],
            'slug' => (string) $venue['slug'],
            'url' => self::baseUrl() . '/hotels/' . rawurlencode((string) $venue['slug']),
            'locality' => (string) ($venue['localityName'] ?? ''),
            'city' => (string) ($venue['cityName'] ?? ''),
            'active' => (bool) ($venue['isActive'] ?? false),
            'featured' => (bool) ($venue['highlighted'] ?? false),
            'google_rating' => $venue['googleRating'] ?? null,
            'price_per_plate' => $venue['pricePerPlate'] ?? null,
        ], $items);

        return ['items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    public static function toolGetVenue(array $args): array {
        $identifier = trim((string) $args['identifier']);
        $db = self::database();
        if (ctype_digit($identifier)) {
            $stmt = $db->prepare('SELECT hotel_slug FROM link_hotels WHERE id = ? LIMIT 1');
            $stmt->execute([(int) $identifier]);
        } else {
            $stmt = $db->prepare('SELECT hotel_slug FROM link_hotels WHERE hotel_slug = ? LIMIT 1');
            $stmt->execute([$identifier]);
        }
        $slug = $stmt->fetchColumn();
        if (!is_string($slug) || $slug === '') {
            throw new InvalidArgumentException('Venue not found.');
        }
        $form = adminLoadVenueFormData($slug);
        $venue = getVenueBySlug($slug, false);
        if (!$form || !$venue) {
            throw new RuntimeException('Venue details could not be loaded.');
        }

        $images = [];
        foreach (_adminParseImageEntries((string) $form['image_entries']) as $image) {
            $images[] = [
                'url' => $image['url'],
                'caption' => $image['caption'],
                'featured' => (bool) $image['is_featured'],
            ];
        }
        $collectionIds = array_map('intval', $form['selected_collection_ids'] ?? []);
        $collections = [];
        if ($collectionIds) {
            $placeholders = implode(',', array_fill(0, count($collectionIds), '?'));
            $collectionStmt = $db->prepare('SELECT id, collection_name FROM link_collection WHERE id IN (' . $placeholders . ') ORDER BY collection_name');
            $collectionStmt->execute($collectionIds);
            foreach ($collectionStmt->fetchAll(PDO::FETCH_ASSOC) as $collection) {
                $id = (int) $collection['id'];
                $collections[] = [
                    'id' => $id,
                    'name' => (string) $collection['collection_name'],
                    'position' => (int) ($form['collection_positions'][$id] ?? 0),
                ];
            }
        }

        return [
            'id' => (int) $form['id'],
            'name' => (string) $form['name'],
            'slug' => (string) $form['slug'],
            'url' => self::baseUrl() . '/hotels/' . rawurlencode((string) $form['slug']),
            'locality' => (string) $form['location_label'],
            'city_name' => (string) $form['city_name'],
            'state_name' => (string) $form['state_name'],
            'country_code' => (string) $form['country_code'],
            'latitude' => $form['latitude'] === '' ? null : (float) $form['latitude'],
            'longitude' => $form['longitude'] === '' ? null : (float) $form['longitude'],
            'distance_text' => (string) $form['distance_text'],
            'website_url' => (string) $form['hotel_details_link'],
            'description' => (string) $form['description'],
            'star_rating' => (string) $form['star_rating'],
            'google_rating' => $form['google_rating'] === '' ? null : (float) $form['google_rating'],
            'google_user_ratings_total' => $form['google_user_ratings_total'] === '' ? null : (int) $form['google_user_ratings_total'],
            'base_price' => $form['base_price'] === '' ? null : (int) $form['base_price'],
            'taxes' => $form['taxes'] === '' ? null : (int) $form['taxes'],
            'discounted_price' => $form['discounted_price'] === '' ? null : (int) $form['discounted_price'],
            'discount_percentage' => $form['discount_percentage'] === '' ? null : (int) $form['discount_percentage'],
            'reward_points' => $form['reward_points'] === '' ? null : (int) $form['reward_points'],
            'is_per_night' => (bool) $form['is_per_night'],
            'dnd_status' => (bool) $form['dnd_status'],
            'highlighted' => (bool) $form['highlighted'],
            'price_per_plate' => (int) $form['price_per_plate'],
            'package_cost' => (string) $form['package_cost'],
            'capacity_min' => (int) $form['capacity_min'],
            'capacity_max' => (int) $form['capacity_max'],
            'rooms' => (int) $form['rooms'],
            'acres' => $form['acres'] === '' ? null : (float) $form['acres'],
            'venue_type_ids' => array_map('intval', $form['venue_types']),
            'amenity_ids' => array_map('intval', $form['selected_amenity_ids']),
            'attraction_ids' => array_map('intval', $form['selected_attraction_ids']),
            'collections' => $collections,
            'custom_amenities' => (string) $form['custom_amenities'],
            'images' => $images,
            'active' => (bool) ($venue['isActive'] ?? false),
        ];
    }

    public static function toolCreateVenue(array $args): array {
        return self::saveVenue($args, null);
    }

    public static function toolUpdateVenue(array $args): array {
        $identifier = trim((string) $args['identifier']);
        $db = self::database();
        if (ctype_digit($identifier)) {
            $stmt = $db->prepare('SELECT id, hotel_slug FROM link_hotels WHERE id = ? LIMIT 1');
            $stmt->execute([(int) $identifier]);
        } else {
            $stmt = $db->prepare('SELECT id, hotel_slug FROM link_hotels WHERE hotel_slug = ? LIMIT 1');
            $stmt->execute([$identifier]);
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('Venue not found.');
        }
        $result = self::saveVenue($args, (int) $row['id']);
        return $result;
    }

    private static function saveVenue(array $args, ?int $existingId): array {
        $post = adminVenueDefaults();
        if ($existingId !== null) {
            $stmt = self::database()->prepare('SELECT hotel_slug FROM link_hotels WHERE id = ? LIMIT 1');
            $stmt->execute([$existingId]);
            $slug = $stmt->fetchColumn();
            $loaded = is_string($slug) ? adminLoadVenueFormData($slug) : null;
            if (!$loaded) {
                throw new InvalidArgumentException('Venue not found.');
            }
            $post = array_merge($post, $loaded);
            $post['amenities'] = array_map('strval', $loaded['selected_amenity_ids']);
            $post['attractions'] = array_map('strval', $loaded['selected_attraction_ids']);
            $post['collections'] = array_map('strval', $loaded['selected_collection_ids']);
            $post['collection_positions'] = $loaded['collection_positions'];
        }

        $fieldMap = [
            'name' => 'name', 'slug' => 'slug', 'locality' => 'location_label',
            'city_name' => 'city_name', 'state_name' => 'state_name', 'country_code' => 'country_code',
            'latitude' => 'latitude', 'longitude' => 'longitude', 'distance_text' => 'distance_text',
            'website_url' => 'hotel_details_link', 'description' => 'description',
            'star_rating' => 'star_rating', 'google_rating' => 'google_rating',
            'google_user_ratings_total' => 'google_user_ratings_total', 'base_price' => 'base_price',
            'taxes' => 'taxes', 'discounted_price' => 'discounted_price',
            'discount_percentage' => 'discount_percentage', 'reward_points' => 'reward_points',
            'is_per_night' => 'is_per_night', 'dnd_status' => 'dnd_status',
            'highlighted' => 'highlighted', 'price_per_plate' => 'price_per_plate',
            'package_cost' => 'package_cost', 'capacity_min' => 'capacity_min',
            'capacity_max' => 'capacity_max', 'rooms' => 'rooms', 'acres' => 'acres',
            'price_range_id' => 'price_range_id', 'capacity_category_id' => 'capacity_category_id',
            'custom_amenities' => 'custom_amenities',
        ];
        foreach ($fieldMap as $input => $field) {
            if (array_key_exists($input, $args)) {
                $post[$field] = $args[$input];
            }
        }
        foreach (['is_per_night', 'dnd_status', 'highlighted'] as $field) {
            if (array_key_exists($field, $args) && !$args[$field]) {
                unset($post[$field]);
            }
        }
        if (array_key_exists('website_url', $args)) {
            self::validateWebsiteUrl((string) $args['website_url']);
        }
        if ($existingId === null && empty($post['slug'])) {
            $post['slug'] = _slugify((string) ($post['name'] ?? ''));
        }
        if ($existingId === null && !isset($args['highlighted'])) {
            $post['highlighted'] = false;
        }

        foreach ([
            'venue_type_ids' => 'venue_types',
            'amenity_ids' => 'amenities',
            'attraction_ids' => 'attractions',
        ] as $input => $field) {
            if (array_key_exists($input, $args)) {
                $post[$field] = array_map('strval', $args[$input]);
            }
        }

        if (array_key_exists('collections', $args)) {
            $post['collections'] = [];
            $post['collection_positions'] = [];
            foreach ($args['collections'] as $collection) {
                $collectionId = (int) $collection['id'];
                $post['collections'][] = (string) $collectionId;
                $post['collection_positions'][$collectionId] = (int) ($collection['position'] ?? 0);
            }
        }

        if (array_key_exists('images', $args)) {
            $lines = [];
            foreach ($args['images'] as $image) {
                $url = trim((string) $image['url']);
                self::validateImageUrl($url);
                $caption = trim((string) ($image['caption'] ?? ''));
                $line = $caption === '' ? $url : $url . ' | ' . $caption;
                $lines[] = !empty($image['featured']) ? '* ' . $line : $line;
            }
            $post['image_entries'] = implode("\n", $lines);
        }

        $result = adminSaveVenue($post, [], $existingId);
        if (empty($result['success'])) {
            throw new RuntimeException((string) ($result['error'] ?? 'Venue could not be saved.'));
        }
        return [
            'id' => (int) $result['id'],
            'slug' => (string) $result['slug'],
            'url' => self::baseUrl() . '/hotels/' . rawurlencode((string) $result['slug']),
            'venue' => self::toolGetVenue(['identifier' => (string) $result['slug']]),
        ];
    }

    public static function toolListLocations(array $args): array {
        $stmt = self::database()->query(
            "SELECT locality_name AS name, COUNT(*) AS venue_count
               FROM link_hotels
              WHERE locality_name IS NOT NULL AND TRIM(locality_name) <> ''
              GROUP BY locality_name
              ORDER BY locality_name"
        );
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $search = trim((string) ($args['search'] ?? ''));
        if ($search !== '') {
            $items = array_values(array_filter($items, static fn(array $item): bool =>
                stripos((string) $item['name'], $search) !== false
            ));
        }
        return ['items' => $items, 'total' => count($items)];
    }

    public static function toolRenameLocation(array $args): array {
        $name = trim((string) $args['name']);
        $newName = trim((string) $args['new_name']);
        if ($name === '' || $newName === '' || strcasecmp($name, $newName) === 0) {
            throw new InvalidArgumentException('Provide distinct, non-empty location names.');
        }
        $db = self::database();
        $count = $db->prepare('SELECT COUNT(*) FROM link_hotels WHERE locality_name = ?');
        $count->execute([$name]);
        $actualCount = (int) $count->fetchColumn();
        if ($actualCount !== (int) $args['expected_count']) {
            throw new RuntimeException('The venue count changed. Refresh list_locations and retry.');
        }
        if ($actualCount === 0) {
            throw new InvalidArgumentException('Location not found.');
        }
        $exists = $db->prepare('SELECT 1 FROM link_hotels WHERE locality_name = ? LIMIT 1');
        $exists->execute([$newName]);
        if ($exists->fetchColumn()) {
            throw new InvalidArgumentException('The new locality already exists; choose a different name to avoid merging locations.');
        }
        $update = $db->prepare('UPDATE link_hotels SET locality_name = ? WHERE locality_name = ?');
        $update->execute([$newName, $name]);
        return ['old_name' => $name, 'new_name' => $newName, 'updated_venues' => $update->rowCount()];
    }

    public static function toolListCollections(array $args): array {
        $items = getCollections();
        return [
            'items' => $items,
            'total' => count($items),
        ];
    }

    public static function toolSaveCollection(array $args): array {
        $name = trim((string) $args['name']);
        if ($name === '') {
            throw new InvalidArgumentException('Collection name is required.');
        }
        $db = self::database();
        if (isset($args['id'])) {
            $id = (int) $args['id'];
            $exists = $db->prepare('SELECT id FROM link_collection WHERE id = ?');
            $exists->execute([$id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('Collection not found.');
            }
            $duplicate = $db->prepare('SELECT id FROM link_collection WHERE LOWER(collection_name) = LOWER(?) AND id <> ?');
            $duplicate->execute([$name, $id]);
            if ($duplicate->fetchColumn()) {
                throw new InvalidArgumentException('A collection with that name already exists.');
            }
            $update = $db->prepare('UPDATE link_collection SET collection_name = ? WHERE id = ?');
            $update->execute([$name, $id]);
        } else {
            $duplicate = $db->prepare('SELECT id FROM link_collection WHERE LOWER(collection_name) = LOWER(?)');
            $duplicate->execute([$name]);
            if ($duplicate->fetchColumn()) {
                throw new InvalidArgumentException('A collection with that name already exists.');
            }
            $insert = $db->prepare('INSERT INTO link_collection (collection_name) VALUES (?)');
            $insert->execute([$name]);
            $id = (int) $db->lastInsertId();
        }
        return ['id' => $id, 'name' => $name];
    }

    public static function toolListAttractions(array $args): array {
        $stmt = self::database()->query(
            'SELECT a.id, a.attraction_name AS name, COUNT(DISTINCT ah.hotel_id) AS venue_count
               FROM link_attraction a
               LEFT JOIN link_attraction_hotel ah ON ah.attraction_id = a.id
              GROUP BY a.id, a.attraction_name
              ORDER BY a.attraction_name'
        );
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $items, 'total' => count($items)];
    }

    public static function toolSaveAttraction(array $args): array {
        $name = trim((string) $args['name']);
        if ($name === '') {
            throw new InvalidArgumentException('Attraction name is required.');
        }
        $db = self::database();
        if (isset($args['id'])) {
            $id = (int) $args['id'];
            $exists = $db->prepare('SELECT id FROM link_attraction WHERE id = ?');
            $exists->execute([$id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('Attraction not found.');
            }
            $duplicate = $db->prepare('SELECT id FROM link_attraction WHERE LOWER(attraction_name) = LOWER(?) AND id <> ?');
            $duplicate->execute([$name, $id]);
            if ($duplicate->fetchColumn()) {
                throw new InvalidArgumentException('An attraction with that name already exists.');
            }
            $update = $db->prepare('UPDATE link_attraction SET attraction_name = ? WHERE id = ?');
            $update->execute([$name, $id]);
        } else {
            $duplicate = $db->prepare('SELECT id FROM link_attraction WHERE LOWER(attraction_name) = LOWER(?)');
            $duplicate->execute([$name]);
            if ($duplicate->fetchColumn()) {
                throw new InvalidArgumentException('An attraction with that name already exists.');
            }
            $insert = $db->prepare('INSERT INTO link_attraction (attraction_name) VALUES (?)');
            $insert->execute([$name]);
            $id = (int) $db->lastInsertId();
        }
        return ['id' => $id, 'name' => $name];
    }

    public static function toolListAmenities(array $args): array {
        $stmt = self::database()->query(
            'SELECT id, name, slug, is_active AS active
               FROM link_amenities
              ORDER BY name'
        );
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => $items, 'total' => count($items)];
    }

    public static function toolSaveAmenity(array $args): array {
        $name = trim((string) $args['name']);
        if ($name === '') {
            throw new InvalidArgumentException('Amenity name is required.');
        }
        $slug = _slugify($name);
        if ($slug === '') {
            throw new InvalidArgumentException('Amenity name must contain letters or numbers.');
        }
        $db = self::database();
        $active = array_key_exists('active', $args) ? (int) $args['active'] : 1;
        if (isset($args['id'])) {
            $id = (int) $args['id'];
            $exists = $db->prepare('SELECT id FROM link_amenities WHERE id = ?');
            $exists->execute([$id]);
            if (!$exists->fetchColumn()) {
                throw new InvalidArgumentException('Amenity not found.');
            }
            $duplicate = $db->prepare('SELECT id FROM link_amenities WHERE LOWER(name) = LOWER(?) AND id <> ?');
            $duplicate->execute([$name, $id]);
            if ($duplicate->fetchColumn()) {
                throw new InvalidArgumentException('An amenity with that name already exists.');
            }
            if (!array_key_exists('active', $args)) {
                $read = $db->prepare('SELECT is_active FROM link_amenities WHERE id = ?');
                $read->execute([$id]);
                $active = (int) $read->fetchColumn();
            }
            $update = $db->prepare('UPDATE link_amenities SET name = ?, slug = ?, is_active = ? WHERE id = ?');
            $update->execute([$name, $slug, $active, $id]);
        } else {
            $duplicate = $db->prepare('SELECT id FROM link_amenities WHERE LOWER(name) = LOWER(?)');
            $duplicate->execute([$name]);
            if ($duplicate->fetchColumn()) {
                throw new InvalidArgumentException('An amenity with that name already exists.');
            }
            $insert = $db->prepare('INSERT INTO link_amenities (name, slug, is_active, icon, icon_type_name) VALUES (?, ?, ?, NULL, NULL)');
            $insert->execute([$name, $slug, $active]);
            $id = (int) $db->lastInsertId();
        }
        return ['id' => $id, 'name' => $name, 'slug' => $slug, 'active' => (bool) $active];
    }

    public static function toolListBlogCategories(array $args): array {
        $items = getAllBlogCategories(true);
        return ['items' => $items, 'total' => count($items)];
    }

    public static function toolSaveBlogCategory(array $args): array {
        if (isset($args['id'])) {
            $existing = getBlogCategoryById((int) $args['id']);
            if (!$existing) {
                throw new InvalidArgumentException('Blog category not found.');
            }
            $args = array_merge($existing, $args);
        }
        $result = saveBlogCategory($args, isset($args['id']) ? (int) $args['id'] : null);
        if (empty($result['success'])) {
            throw new RuntimeException((string) ($result['error'] ?? 'Blog category could not be saved.'));
        }
        return $result;
    }

    public static function toolListBlogs(array $args): array {
        $db = _getBlogDb();
        $conditions = [];
        $params = [];
        if (isset($args['status'])) {
            $conditions[] = 'b.status = :status';
            $params[':status'] = $args['status'];
        }
        if (isset($args['category_id'])) {
            $conditions[] = 'b.category_id = :category_id';
            $params[':category_id'] = (int) $args['category_id'];
        }
        if (!empty($args['search'])) {
            $conditions[] = '(b.title LIKE :search OR b.content LIKE :search OR b.tags LIKE :search)';
            $params[':search'] = '%' . trim((string) $args['search']) . '%';
        }
        $where = $conditions ? 'WHERE ' . implode(' AND ', $conditions) : '';
        $count = $db->prepare("SELECT COUNT(*) FROM link_blogs b {$where}");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $limit = (int) ($args['limit'] ?? 20);
        $offset = (int) ($args['offset'] ?? 0);
        $stmt = $db->prepare("
            SELECT b.id, b.category_id, b.title, b.slug, b.excerpt, b.featured_image,
                   b.author, b.tags, b.status, b.meta_title, b.meta_description,
                   b.canonical_url, b.og_image, b.created_at, b.updated_at, b.published_at,
                   c.name AS category_name
              FROM link_blogs b
              LEFT JOIN link_blog_categories c ON c.id = b.category_id
              {$where}
             ORDER BY b.published_at DESC, b.id DESC
             LIMIT :limit OFFSET :offset
        ");
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        return [
            'items' => _withDefaultBlogBanners($stmt->fetchAll(PDO::FETCH_ASSOC)),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ];
    }

    public static function toolGetBlog(array $args): array {
        $identifier = trim((string) $args['identifier']);
        $blog = ctype_digit($identifier)
            ? getBlogById((int) $identifier)
            : getBlogBySlug($identifier, false);
        if (!$blog) {
            throw new InvalidArgumentException('Blog post not found.');
        }
        $blog['url'] = self::baseUrl() . '/blog/' . rawurlencode((string) $blog['slug']);
        return $blog;
    }

    public static function toolCreateBlog(array $args, array $authorization): array {
        $status = (string) ($args['status'] ?? 'draft');
        if ($status === 'published') {
            self::requireScope($authorization['scopes'], 'mcp:publish');
        }
        $post = self::prepareBlogPayload($args, null);
        $result = saveBlog($post, [], null);
        if (empty($result['success'])) {
            throw new RuntimeException((string) ($result['error'] ?? 'Blog could not be created.'));
        }
        return [
            'id' => (int) $result['id'],
            'slug' => (string) $result['slug'],
            'url' => self::baseUrl() . '/blog/' . rawurlencode((string) $result['slug']),
            'status' => $status,
        ];
    }

    public static function toolUpdateBlog(array $args, array $authorization): array {
        $current = self::toolGetBlog(['identifier' => (string) $args['identifier']]);
        if (!hash_equals((string) $current['updated_at'], (string) $args['expected_updated_at'])) {
            throw new RuntimeException('The blog changed since it was read. Fetch it again before updating.');
        }
        $changes = $args;
        unset($changes['identifier'], $changes['expected_updated_at']);
        $status = (string) ($changes['status'] ?? $current['status']);
        if ($status === 'published') {
            self::requireScope($authorization['scopes'], 'mcp:publish');
        }
        $post = self::prepareBlogPayload(array_merge($current, $changes), $current);
        $result = saveBlog($post, [], (int) $current['id']);
        if (empty($result['success'])) {
            throw new RuntimeException((string) ($result['error'] ?? 'Blog could not be updated.'));
        }
        return [
            'id' => (int) $result['id'],
            'slug' => (string) $result['slug'],
            'url' => self::baseUrl() . '/blog/' . rawurlencode((string) $result['slug']),
            'status' => $status,
            'blog' => self::toolGetBlog(['identifier' => (string) $result['id']]),
        ];
    }

    private static function prepareBlogPayload(array $input, ?array $existing): array {
        $post = $input;
        $post['title'] = trim((string) ($input['title'] ?? ''));
        $post['content'] = self::sanitizeBlogHtml((string) ($input['content'] ?? ''));
        if ($post['title'] === '' || trim(strip_tags($post['content'])) === '') {
            throw new InvalidArgumentException('A title and non-empty blog content are required.');
        }
        $post['status'] = (string) ($input['status'] ?? ($existing['status'] ?? 'draft'));
        if (!in_array($post['status'], ['draft', 'published'], true)) {
            throw new InvalidArgumentException('Blog status must be draft or published.');
        }
        $categoryId = !empty($input['category_id']) ? (int) $input['category_id'] : null;
        if ($categoryId !== null && !getBlogCategoryById($categoryId)) {
            throw new InvalidArgumentException('Blog category not found.');
        }
        $post['category_id'] = $categoryId;
        foreach (['featured_image', 'og_image'] as $imageField) {
            $image = trim((string) ($input[$imageField] ?? ''));
            if ($image !== '') {
                self::validateImageUrl($image);
            }
            $post[$imageField] = $image;
        }
        $faq = trim((string) ($input['schema_faq_json'] ?? ''));
        if ($faq !== '' && !is_array(json_decode($faq, true))) {
            throw new InvalidArgumentException('schema_faq_json must be valid JSON.');
        }
        if (isset($input['published_at']) && trim((string) $input['published_at']) !== '') {
            $date = DateTime::createFromFormat('Y-m-d H:i:s', (string) $input['published_at']);
            $errors = DateTime::getLastErrors();
            if (!$date || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                throw new InvalidArgumentException('published_at must use YYYY-MM-DD HH:MM:SS.');
            }
            $post['published_at'] = $date->format('Y-m-d H:i:s');
        } elseif ($existing !== null) {
            $post['published_at'] = (string) $existing['published_at'];
        }
        return $post;
    }

    private static function sanitizeBlogHtml(string $html): string {
        if (strlen($html) > 500000) {
            throw new InvalidArgumentException('Blog content exceeds the 500 KB limit.');
        }
        if (!class_exists(DOMDocument::class)) {
            throw new RuntimeException('The PHP DOM extension is required to safely process blog HTML.');
        }
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $loaded = $document->loadHTML('<?xml encoding="UTF-8"><div id="mcp-root">' . $html . '</div>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded) {
            throw new InvalidArgumentException('Blog content HTML could not be parsed.');
        }
        $xpath = new DOMXPath($document);
        $roots = $xpath->query('//*[@id="mcp-root"]');
        $root = $roots && $roots->length ? $roots->item(0) : null;
        if (!$root instanceof DOMElement) {
            throw new InvalidArgumentException('Blog content HTML could not be parsed.');
        }

        $allowed = [
            'p', 'br', 'hr', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i',
            'u', 's', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'a', 'img',
            'figure', 'figcaption', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th',
            'td', 'div', 'span', 'sup', 'sub',
        ];
        self::sanitizeHtmlNode($root, $allowed);
        $output = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $output .= $document->saveHTML($child);
        }
        return trim($output);
    }

    private static function sanitizeHtmlNode(DOMNode $node, array $allowed): void {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMComment) {
                $node->removeChild($child);
                continue;
            }
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'textarea', 'button', 'svg', 'math'], true)) {
                    $node->removeChild($child);
                    continue;
                }
                if (!in_array($tag, $allowed, true)) {
                    self::sanitizeHtmlNode($child, $allowed);
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }
                $attributes = [];
                if ($tag === 'a') {
                    $attributes = ['href', 'title', 'target'];
                } elseif ($tag === 'img') {
                    $attributes = ['src', 'alt', 'title', 'width', 'height'];
                } elseif (in_array($tag, ['td', 'th'], true)) {
                    $attributes = ['colspan', 'rowspan'];
                }
                foreach (iterator_to_array($child->attributes) as $attribute) {
                    $name = strtolower($attribute->name);
                    $value = trim($attribute->value);
                    if (!in_array($name, $attributes, true)) {
                        $child->removeAttributeNode($attribute);
                        continue;
                    }
                    if ($name === 'href' && !self::validLinkUrl($value)) {
                        $child->removeAttribute($name);
                    } elseif ($name === 'src' && !self::validImageUrl($value)) {
                        $child->removeAttribute($name);
                    } elseif (in_array($name, ['width', 'height', 'colspan', 'rowspan'], true)
                        && !preg_match('/^\d{1,4}$/D', $value)) {
                        $child->removeAttribute($name);
                    } elseif ($name === 'target' && $value !== '_blank') {
                        $child->removeAttribute($name);
                    }
                }
                if ($tag === 'a' && $child->getAttribute('target') === '_blank') {
                    $child->setAttribute('rel', 'noopener noreferrer');
                }
                self::sanitizeHtmlNode($child, $allowed);
            }
        }
    }

    private static function validLinkUrl(string $url): bool {
        if ($url === '' || preg_match('/[\x00-\x20]/', $url)) {
            return false;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return true;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https', 'mailto'], true);
    }

    private static function validImageUrl(string $url): bool {
        try {
            self::validateImageUrl($url);
            return true;
        } catch (InvalidArgumentException $e) {
            return false;
        }
    }

    private static function validateWebsiteUrl(string $url): void {
        if ($url === '') {
            return;
        }
        $parts = parse_url($url);
        if (!$parts || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new InvalidArgumentException('website_url must be a valid HTTP or HTTPS URL.');
        }
    }

    private static function validateImageUrl(string $url): void {
        if ($url === '' || preg_match('/[\x00-\x20]/', $url)) {
            throw new InvalidArgumentException('Image URL is empty or invalid.');
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')
            && str_starts_with($url, '/assets/uploads/')) {
            return;
        }
        $parts = parse_url($url);
        $base = parse_url(self::baseUrl());
        if (!$parts || !isset($parts['scheme'], $parts['host'])
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || strtolower((string) $parts['host']) !== strtolower((string) ($base['host'] ?? ''))) {
            throw new InvalidArgumentException('Use a site-uploaded image URL or a public URL on this site.');
        }
    }

    public static function toolUploadImage(array $args, array $authorization): array {
        self::requireScope($authorization['scopes'], 'mcp:upload');
        $hasFile = !empty($args['file']);
        $hasBase64 = !empty($args['image_base64']);
        if ((int) $hasFile + (int) $hasBase64 !== 1) {
            throw new InvalidArgumentException('Provide exactly one of file or image_base64.');
        }

        if ($hasFile) {
            $file = $args['file'];
            if (is_string($file)) {
                $decoded = json_decode($file, true);
                $file = is_array($decoded) ? $decoded : ['download_url' => $file];
            }
            if (!is_array($file) || !is_string($file['download_url'] ?? null)) {
                throw new InvalidArgumentException('ChatGPT file reference is missing download_url.');
            }
            $binary = self::downloadChatGptFile($file['download_url']);
            $filename = (string) ($args['filename'] ?? $file['file_name'] ?? 'chatgpt-image');
        } else {
            $encoded = (string) $args['image_base64'];
            if (preg_match('/^data:image\/[a-z0-9.+-]+;base64,/i', $encoded)) {
                $encoded = substr($encoded, (int) strpos($encoded, ',') + 1);
            }
            if (strlen($encoded) > (int) ceil(self::IMAGE_MAX_BYTES * 4 / 3) + 8) {
                throw new InvalidArgumentException('Image exceeds the 8 MB size limit.');
            }
            $binary = base64_decode($encoded, true);
            if (!is_string($binary)) {
                throw new InvalidArgumentException('image_base64 is not valid base64.');
            }
            $filename = (string) ($args['filename'] ?? 'mcp-image');
        }

        return self::storeImageBytes(
            $binary,
            (string) $args['target'],
            $filename,
            (string) ($args['alt_text'] ?? '')
        );
    }

    private static function downloadChatGptFile(string $url): string {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The PHP cURL extension is required for ChatGPT file attachments.');
        }
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!$parts || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
            || !self::isChatGptFileHost($host)) {
            throw new InvalidArgumentException('File URL must be an HTTPS ChatGPT/OpenAI file URL.');
        }

        $addresses = gethostbynamel($host);
        if (!is_array($addresses) || !$addresses) {
            throw new RuntimeException('ChatGPT file host could not be resolved.');
        }
        $publicAddress = null;
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $publicAddress = $address;
                break;
            }
        }
        if ($publicAddress === null) {
            throw new InvalidArgumentException('ChatGPT file host resolved to a non-public address.');
        }

        $bytes = '';
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Could not initialize the image download.');
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$host . ':443:' . $publicAddress],
            CURLOPT_USERAGENT => 'BoutiqueHotels-MCP/1.0',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes): int {
                if (strlen($bytes) + strlen($chunk) > self::IMAGE_MAX_BYTES) {
                    return 0;
                }
                $bytes .= $chunk;
                return strlen($chunk);
            },
        ]);
        $success = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if ($success === false || $status < 200 || $status >= 300) {
            throw new RuntimeException($status === 0
                ? 'ChatGPT image download failed: ' . ($error ?: 'network error')
                : 'ChatGPT image download returned HTTP ' . $status . '.');
        }
        return $bytes;
    }

    private static function isChatGptFileHost(string $host): bool {
        foreach (['oaiusercontent.com', 'openai.com', 'chatgpt.com'] as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }
        return false;
    }

    private static function storeImageBytes(string $binary, string $target, string $filename, string $altText, ?string $stableKey = null): array {
        if (!in_array($target, ['blog', 'venue'], true)) {
            throw new InvalidArgumentException('Image target must be blog or venue.');
        }
        if ($binary === '' || strlen($binary) > self::IMAGE_MAX_BYTES) {
            throw new InvalidArgumentException('Image must be non-empty and no larger than 8 MB.');
        }
        $image = @getimagesizefromstring($binary);
        $mimeToExtension = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
        ];
        $mime = (string) ($image['mime'] ?? '');
        if (!$image || !isset($mimeToExtension[$mime])) {
            throw new InvalidArgumentException('Use a valid JPEG, PNG, WebP, or GIF image. SVG and other formats are not accepted.');
        }
        $width = (int) ($image[0] ?? 0);
        $height = (int) ($image[1] ?? 0);
        if ($width < 1 || $height < 1 || $width > self::IMAGE_MAX_DIMENSION
            || $height > self::IMAGE_MAX_DIMENSION || $width * $height > self::IMAGE_MAX_PIXELS) {
            throw new InvalidArgumentException('Image dimensions exceed the processing limit.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        if ($finfo->buffer($binary) !== $mime) {
            throw new InvalidArgumentException('Image content does not match its detected file type.');
        }

        $extension = $mimeToExtension[$mime];
        $suppliedExtension = strtolower(pathinfo(basename($filename), PATHINFO_EXTENSION));
        if ($suppliedExtension !== '' && !in_array($suppliedExtension, [$extension, $extension === 'jpg' ? 'jpeg' : $extension], true)) {
            throw new InvalidArgumentException('Filename extension does not match the image content.');
        }
        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo(basename($filename), PATHINFO_FILENAME)) ?: 'image';
        $safeName = trim(substr($safeName, 0, 60), '-_');
        if ($safeName === '') {
            $safeName = 'image';
        }
        $stablePart = $stableKey !== null
            ? substr(hash('sha256', $stableKey), 0, 32)
            : bin2hex(random_bytes(16));
        $filenameOnDisk = 'mcp-' . $safeName . '-' . $stablePart . '.' . $extension;
        $relativeDirectory = $target === 'blog' ? '/assets/uploads/blogs/mcp' : '/assets/uploads/venues/mcp';
        $directory = dirname(__DIR__) . $relativeDirectory;
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the image upload directory.');
        }
        $destination = $directory . DIRECTORY_SEPARATOR . $filenameOnDisk;
        $sha256 = hash('sha256', $binary);
        if (is_file($destination)) {
            if (!hash_equals(hash_file('sha256', $destination) ?: '', $sha256)) {
                throw new RuntimeException('An image already exists at the generated filename with different content.');
            }
        } else {
            $handle = fopen($destination, 'xb');
            if ($handle === false) {
                throw new RuntimeException('Could not create the image file.');
            }
            try {
                if (!flock($handle, LOCK_EX)) {
                    throw new RuntimeException('Could not lock the new image file.');
                }
                $offset = 0;
                $length = strlen($binary);
                while ($offset < $length) {
                    $written = fwrite($handle, substr($binary, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Image file write did not complete.');
                    }
                    $offset += $written;
                }
                fflush($handle);
                flock($handle, LOCK_UN);
            } catch (Throwable $e) {
                fclose($handle);
                @unlink($destination);
                throw $e;
            }
            fclose($handle);
        }

        $url = self::baseUrl() . $relativeDirectory . '/' . rawurlencode($filenameOnDisk);
        return [
            'url' => $url,
            'filename' => $filenameOnDisk,
            'target' => $target,
            'mime_type' => $mime,
            'bytes' => strlen($binary),
            'width' => $width,
            'height' => $height,
            'sha256' => $sha256,
            'alt_text' => mb_substr(trim($altText), 0, 500),
        ];
    }

    private static function chunkRoot(): string {
        $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'boutiquehotelsudaipur-mcp-' . substr(hash('sha256', __DIR__), 0, 16);
        $documentRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $parent = dirname($root);
        if ($documentRoot && str_starts_with(strtolower(realpath($parent) ?: $parent), strtolower($documentRoot))) {
            throw new RuntimeException('Temporary upload storage must be outside the public document root.');
        }
        if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('Could not create private temporary upload storage.');
        }
        @chmod($root, 0700);
        return $root;
    }

    private static function chunkDirectory(string $clientId, string $uploadId): string {
        if (!preg_match('/^[A-Za-z0-9._-]{1,80}$/D', $uploadId)) {
            throw new InvalidArgumentException('upload_id must contain 1–80 letters, digits, dot, underscore, or hyphen.');
        }
        return self::chunkRoot() . DIRECTORY_SEPARATOR
            . hash('sha256', $clientId) . DIRECTORY_SEPARATOR
            . hash('sha256', $uploadId);
    }

    public static function toolUploadImageChunk(array $args, array $authorization): array {
        self::requireScope($authorization['scopes'], 'mcp:upload');
        $uploadId = (string) $args['upload_id'];
        $clientId = (string) $authorization['client_id'];
        $directory = self::chunkDirectory($clientId, $uploadId);
        $parent = dirname($directory);
        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new RuntimeException('Could not create private upload session storage.');
        }
        @chmod($parent, 0700);
        self::cleanupExpiredChunkSessions();
        $lockPath = $directory . '.lock';
        $lock = fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Could not lock this upload session.');
        }
        try {
            if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Could not create the upload session.');
            }
            $manifestPath = $directory . DIRECTORY_SEPARATOR . 'manifest.json';
            $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
            $total = (int) $args['total_chunks'];
            $index = (int) $args['chunk_index'];
            $encoded = (string) $args['chunk_data'];
            if ($total < 1 || $total > 200 || $index < 0 || $index >= $total
                || $encoded === '' || strlen($encoded) > self::CHUNK_SIZE || strlen($encoded) % 4 !== 0
                || base64_decode($encoded, true) === false
                || ($index < $total - 1 && strpos($encoded, '=') !== false)) {
                throw new InvalidArgumentException('Use valid base64 chunks up to 64 KB, split on four-character boundaries; only the final chunk may contain padding.');
            }

            if (!is_array($manifest)) {
                $sessions = glob($parent . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
                if (count($sessions) >= 5) {
                    throw new RuntimeException('Complete or abandon an existing upload before starting another.');
                }
                $manifest = [
                    'upload_id' => $uploadId,
                    'client_id_hash' => hash('sha256', $clientId),
                    'target' => (string) $args['target'],
                    'total_chunks' => $total,
                    'created_at' => time(),
                    'expires_at' => time() + self::CHUNK_TTL,
                    'filename' => (string) ($args['filename'] ?? 'mcp-image'),
                    'alt_text' => (string) ($args['alt_text'] ?? ''),
                    'chunks' => [],
                ];
            }
            if ((int) $manifest['expires_at'] < time()) {
                throw new RuntimeException('Upload session expired. Start a new upload_id.');
            }
            foreach (['target' => (string) $args['target'], 'total_chunks' => $total] as $field => $value) {
                if (($manifest[$field] ?? null) !== $value) {
                    throw new InvalidArgumentException('Upload target and total_chunks must not change during a session.');
                }
            }
            foreach (['filename', 'alt_text'] as $field) {
                if (isset($args[$field]) && $args[$field] !== '' && $manifest[$field] !== (string) $args[$field]) {
                    throw new InvalidArgumentException('Upload metadata cannot change during a session.');
                }
            }
            if (isset($manifest['result'])) {
                return $manifest['result'] + ['complete' => true, 'upload_id' => $uploadId];
            }

            $digest = hash('sha256', $encoded);
            $partPath = $directory . DIRECTORY_SEPARATOR . sprintf('chunk-%03d.part', $index);
            if (isset($manifest['chunks'][$index])) {
                if (!hash_equals((string) $manifest['chunks'][$index], $digest)) {
                    throw new InvalidArgumentException('This chunk index already contains different data.');
                }
            } else {
                $encodedBytes = strlen($encoded);
                $receivedBytes = array_sum(array_map('intval', $manifest['chunk_sizes'] ?? []));
                if ((int) ceil(($receivedBytes + $encodedBytes) * 3 / 4) > self::IMAGE_MAX_BYTES) {
                    throw new InvalidArgumentException('Image exceeds the 8 MB upload limit.');
                }
                if (file_put_contents($partPath, $encoded, LOCK_EX) !== $encodedBytes) {
                    throw new RuntimeException('Could not store image chunk.');
                }
                $manifest['chunks'][$index] = $digest;
                $manifest['chunk_sizes'][$index] = $encodedBytes;
                self::writeManifest($manifestPath, $manifest);
            }

            $missing = [];
            $parts = [];
            for ($part = 0; $part < $total; $part++) {
                $chunkPath = $directory . DIRECTORY_SEPARATOR . sprintf('chunk-%03d.part', $part);
                if (!is_file($chunkPath)) {
                    $missing[] = $part;
                } else {
                    $parts[] = (string) file_get_contents($chunkPath);
                }
            }
            if ($missing) {
                return ['upload_id' => $uploadId, 'complete' => false, 'received' => count($manifest['chunks']), 'missing' => $missing];
            }

            $binary = base64_decode(implode('', $parts), true);
            if (!is_string($binary)) {
                throw new InvalidArgumentException('Assembled image data is invalid.');
            }
            $manifest['result'] = self::storeImageBytes(
                $binary,
                (string) $manifest['target'],
                (string) $manifest['filename'],
                (string) $manifest['alt_text'],
                $clientId . ':' . $uploadId
            );
            self::writeManifest($manifestPath, $manifest);
            foreach (glob($directory . DIRECTORY_SEPARATOR . 'chunk-*.part') ?: [] as $partPath) {
                if (is_file($partPath)) {
                    unlink($partPath);
                }
            }
            return $manifest['result'] + ['upload_id' => $uploadId, 'complete' => true, 'missing' => []];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function writeManifest(string $path, array $manifest): void {
        $tempPath = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || file_put_contents($tempPath, $json, LOCK_EX) === false || !rename($tempPath, $path)) {
            if (is_file($tempPath)) {
                unlink($tempPath);
            }
            throw new RuntimeException('Could not save upload session state.');
        }
        @chmod($path, 0600);
    }

    public static function toolImageUploadStatus(array $args, array $authorization): array {
        $uploadId = (string) $args['upload_id'];
        $directory = self::chunkDirectory((string) $authorization['client_id'], $uploadId);
        $manifestPath = $directory . DIRECTORY_SEPARATOR . 'manifest.json';
        if (!is_file($manifestPath)) {
            throw new InvalidArgumentException('Upload session not found or expired.');
        }
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (!is_array($manifest) || (int) ($manifest['expires_at'] ?? 0) < time()) {
            throw new InvalidArgumentException('Upload session not found or expired.');
        }
        if (isset($manifest['result'])) {
            return $manifest['result'] + ['upload_id' => $uploadId, 'complete' => true];
        }
        $missing = [];
        for ($index = 0; $index < (int) $manifest['total_chunks']; $index++) {
            if (!isset($manifest['chunks'][$index])) {
                $missing[] = $index;
            }
        }
        return [
            'upload_id' => $uploadId,
            'complete' => false,
            'received' => count($manifest['chunks'] ?? []),
            'missing' => $missing,
            'expires_at' => gmdate('c', (int) $manifest['expires_at']),
        ];
    }

    private static function cleanupExpiredChunkSessions(): void {
        $root = self::chunkRoot();
        foreach (glob($root . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $clientDirectory) {
            if (!preg_match('/^[a-f0-9]{64}$/D', basename($clientDirectory))) {
                continue;
            }
            foreach (glob($clientDirectory . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $sessionDirectory) {
                if (!preg_match('/^[a-f0-9]{64}$/D', basename($sessionDirectory))) {
                    continue;
                }
                $manifestPath = $sessionDirectory . DIRECTORY_SEPARATOR . 'manifest.json';
                $manifest = is_file($manifestPath) ? json_decode((string) file_get_contents($manifestPath), true) : null;
                $modifiedAt = filemtime($sessionDirectory) ?: time();
                if (!is_array($manifest) && time() - $modifiedAt < self::CHUNK_TTL) {
                    continue;
                }
                if (!is_array($manifest) || (int) ($manifest['expires_at'] ?? 0) < time()) {
                    $lockPath = $sessionDirectory . '.lock';
                    self::removeChunkSession($sessionDirectory, $lockPath);
                }
            }
        }
    }

    private static function removeChunkSession(string $directory, string $lockPath): void {
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            return;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return;
        }
        try {
            if (!is_dir($directory)) {
                return;
            }
            foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                if (is_file($file) && basename($file) !== '.' && basename($file) !== '..') {
                    unlink($file);
                }
            }
            rmdir($directory);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
