<?php
/**
 * POS - Réponse JSON standardisée
 */
namespace Pos\Http;
class Response
{
    public static function json($data, $statusCode = 200)
    {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE);
        exit;
    }
    public static function success($data = null, $message = null)
    {
        $payload = ['success' => true];
        if ($data !== null) {
            $payload['data'] = $data;
        }
        if ($message !== null) {
            $payload['message'] = $message;
        }
        self::json($payload);
    }
    public static function error($message, $statusCode = 400, $extra = [])
    {
        $payload = ['success' => false, 'message' => $message];
        if (!empty($extra)) {
            $payload = array_merge($payload, $extra);
        }
        self::json($payload, $statusCode);
    }
}