<?php
declare(strict_types=1);

/** An error that maps directly onto an HTTP response. */
final class HttpException extends RuntimeException
{
    /** @param array<string,string> $fields  per-field validation messages */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        public readonly array $extra = []
    ) {
        parent::__construct($message);
    }
}

final class Http
{
    /** HTML-encode user-controlled text for output inside HTML. */
    public static function e(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function apiHeaders(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
    }

    /**
     * JSON_HEX_* escapes < > & ' " as \uXXXX, so even if a client wrongly put
     * the JSON into HTML, user text could not form a tag.
     */
    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        if ($status === 204) {
            exit;
        }
        echo json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        exit;
    }

    public static function error(HttpException $e): never
    {
        $body = ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]];
        if ($e->fields) {
            $body['error']['fields'] = $e->fields;
        }
        foreach ($e->extra as $k => $v) {
            $body['error'][$k] = $v;
        }
        self::json($body, $e->status);
    }

    /** @return array<string,mixed> */
    public static function readJson(): array
    {
        $type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
        if (!str_starts_with($type, 'application/json')) {
            throw new HttpException(415, 'unsupported_media_type', 'Send the body as application/json.');
        }
        $raw = file_get_contents('php://input', false, null, 0, 16385);
        if ($raw === false || strlen($raw) > 16384) {
            throw new HttpException(413, 'payload_too_large', 'Request body is too large.');
        }
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'bad_json', 'The request body is not valid JSON.');
        }
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw new HttpException(400, 'bad_json', 'Expected a JSON object.');
        }
        return $data;
    }
}
