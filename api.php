<?php
/**
 * api.php
 * ウィジェットから送られた質問文を受け取り、site_content.php の
 * 9ページ分の内容(システムプロンプト＋サイト内容)をもとにGeminiに回答させる。
 *
 * リクエスト:  POST { "message": "質問文" }
 * レスポンス:  { "reply": "回答文" } または { "error": "エラーメッセージ" }
 *
 * 【改修の要点（不正アクセス被害を受けての再開発）】
 *  1. APIキーはコードに書かず、Secrets Manager 由来の環境変数から読む（config.php）
 *  2. エラーの詳細（外部APIのメッセージ・送信先URL）は画面に返さず、サーバーのログにだけ残す
 *  3. debug 情報は APP_DEBUG が ON のときだけ返す
 *  4. CORS は許可したサイトだけに絞る（以前は * で誰でも呼べた）
 *  5. サーバーからの通信先を許可リストに限定し、HTTPS 以外・リダイレクトを禁止する
 *  6. 入力から制御文字を取り除く
 *  ※ OS コマンドを実行する関数（exec / system など）は一切使わない
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/site_content.php';

// ---------- 共通処理 ----------

/** JSON を返して終了する */
function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/** 詳細はログにだけ残し、利用者には一般的なメッセージを返す */
function fail(string $publicMessage, string $logDetail, int $status = 500): void
{
    error_log('[chatbot] ' . $logDetail);
    respond(['error' => $publicMessage], $status);
}

/** 文字列から制御文字（改行・タブ以外）を取り除く */
function strip_control_chars(string $text): string
{
    return (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
}

/** 通信先が https かつ許可リストのホストかを確認する */
function is_allowed_url(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https') {
        return false;
    }
    return in_array(strtolower($parts['host'] ?? ''), ALLOWED_HOSTS, true);
}

/** 許可リストを確認したうえで cURL を用意する（HTTPS のみ、リダイレクトは追わない） */
function safe_curl_init(string $url, int $timeoutSec)
{
    if (!is_allowed_url($url)) {
        error_log('[chatbot] blocked outbound request to ' . $url);
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeoutSec,
    ]);
    return $ch;
}

// ---------- CORS（許可したサイトだけ） ----------

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, ALLOWED_ORIGINS, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

// ---------- 入力チェック ----------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'このエンドポイントはPOSTのみ対応しています。'], 405);
}

$rawInput = file_get_contents('php://input', false, null, 0, 4096);
$input = json_decode((string)$rawInput, true);

if (!is_array($input) || !isset($input['message']) || !is_string($input['message'])) {
    respond(['error' => '質問内容が空です。'], 400);
}

$userMessage = trim(strip_control_chars($input['message']));

if ($userMessage === '') {
    respond(['error' => '質問内容が空です。'], 400);
}
if (mb_strlen($userMessage, 'UTF-8') > MAX_MESSAGE_LENGTH) {
    respond(['error' => '質問は' . MAX_MESSAGE_LENGTH . '文字以内で入力してください。'], 400);
}

if (GEMINI_API_KEY === '') {
    fail('現在、AIに接続できません。時間をおいてお試しください。', 'GEMINI_API_KEY is not set');
}

// モデルIDの形式チェック（URL に埋め込むため、許可した文字だけにする）
$safeModel = trim(strip_control_chars(GEMINI_MODEL));
if (!preg_match('/^[a-z0-9.\-]+$/', $safeModel)) {
    fail('現在、AIに接続できません。時間をおいてお試しください。', 'invalid GEMINI_MODEL: ' . $safeModel);
}

$endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . $safeModel . ':generateContent';

// ---------- 外部API ----------

/**
 * Gemini APIを1回呼び出す共通関数。
 * 成功時は ['reply' => ...]、失敗時は ['error' => 利用者向け文言, 'log' => ログ用の詳細] を返す。
 */
function call_gemini(string $endpoint, string $apiKey, string $systemInstructionText, string $userMessage): array
{
    $requestBody = [
        'system_instruction' => ['parts' => [['text' => $systemInstructionText]]],
        'contents' => [['role' => 'user', 'parts' => [['text' => $userMessage]]]],
    ];

    $ch = safe_curl_init($endpoint, 20);
    if ($ch === null) {
        return ['error' => '現在、AIに接続できません。', 'log' => 'endpoint not allowed'];
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS => json_encode($requestBody, JSON_UNESCAPED_UNICODE),
    ]);

    $responseRaw = curl_exec($ch);
    $curlErrno = curl_errno($ch);
    $curlError = curl_error($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlErrno !== 0) {
        return ['error' => '現在、AIに接続できません。時間をおいてお試しください。', 'log' => 'curl error ' . $curlErrno . ': ' . $curlError];
    }

    $responseData = json_decode((string)$responseRaw, true);

    if ($httpStatus === 429) {
        return ['error' => '現在、混み合っています。しばらく時間をおいてから再度お試しください。', 'log' => 'gemini rate limited (429)'];
    }
    if ($httpStatus !== 200 || !is_array($responseData)) {
        $detail = is_array($responseData) && isset($responseData['error']['message'])
            ? $responseData['error']['message']
            : 'no body';
        return ['error' => '回答を取得できませんでした。時間をおいてお試しください。', 'log' => 'gemini HTTP ' . $httpStatus . ': ' . $detail];
    }

    $replyText = $responseData['candidates'][0]['content']['parts'][0]['text'] ?? null;
    if ($replyText === null) {
        $finishReason = $responseData['candidates'][0]['finishReason'] ?? 'unknown';
        return ['error' => '回答を生成できませんでした。質問を変えてお試しください。', 'log' => 'no text, finishReason=' . $finishReason];
    }

    return ['reply' => trim($replyText)];
}

/**
 * Wikipedia日本語版を検索し、最初の記事のタイトルとURLを返す。
 * 見つからない場合や通信エラーの場合はnullを返す。
 */
function search_wikipedia_ja(string $query): ?array
{
    $apiUrl = 'https://ja.wikipedia.org/w/api.php?action=query&list=search&format=json'
        . '&srsearch=' . urlencode($query) . '&srlimit=1&utf8=1';

    $ch = safe_curl_init($apiUrl, 8);
    if ($ch === null) {
        return null;
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['User-Agent: widget-demo-bot/1.0 (embeddable chatbot widget demo)']);
    $result = curl_exec($ch);
    $errno = curl_errno($ch);
    curl_close($ch);

    if ($errno || $result === false) {
        error_log('[chatbot] wikipedia search failed: curl error ' . $errno);
        return null;
    }

    $data = json_decode((string)$result, true);
    $title = $data['query']['search'][0]['title'] ?? '';
    if (!is_string($title) || $title === '') {
        return null;
    }

    return [
        'title' => $title,
        'url' => 'https://ja.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $title)),
    ];
}

/** 応答を返す（debug は APP_DEBUG が ON のときだけ含める） */
function respond_reply(string $reply, array $debug): void
{
    $data = ['reply' => $reply];
    if (APP_DEBUG) {
        $data['debug'] = $debug;
    }
    respond($data);
}

// --- ① まずサイト内容(9ページ)だけで回答させる ---
$systemInstructionText = SYSTEM_INSTRUCTION . "\n" . SITE_CONTENT;
$primary = call_gemini($endpoint, GEMINI_API_KEY, $systemInstructionText, $userMessage);

if (isset($primary['error'])) {
    fail($primary['error'], 'primary: ' . $primary['log'], 502);
}

$debug = ['fallback_triggered' => false];

// 「見つかりませんでした」という言葉さえ含まれていれば拾う（文言の完全一致に依存しない）
if (str_contains($primary['reply'], '見つかりませんでした')) {
    $debug['fallback_triggered'] = true;

    // --- ② サイト内容に無い場合、Gemini自身の知識で簡潔に回答させ、
    //     参考URLはWikipedia検索APIから取得する（通信先は許可リストで限定）
    $searchInstruction = 'あなたはWEBサイトの案内AIです。次の質問について、知っている範囲で'
        . '簡潔に日本語で回答してください。分からない場合は、分からない旨を答えてください。';
    $fallback = call_gemini($endpoint, GEMINI_API_KEY, $searchInstruction, $userMessage);

    if (isset($fallback['error'])) {
        error_log('[chatbot] fallback: ' . $fallback['log']);
        respond_reply($primary['reply'], $debug);
    }

    $reply = $fallback['reply'];
    $wikiHit = search_wikipedia_ja($userMessage);
    $debug['wikipedia_hit'] = $wikiHit['title'] ?? null;

    if ($wikiHit !== null) {
        $reply .= "\n（HP外からの参照：" . $wikiHit['url'] . "）";
    }

    respond_reply($reply, $debug);
}

respond_reply($primary['reply'], $debug);
