<?php
/**
 * api.php
 * ウィジェットから送られた質問文を受け取り、site_content.php の
 * 9ページ分の内容(システムプロンプト＋サイト内容)をもとにGeminiに回答させる。
 *
 * リクエスト:  POST { "message": "質問文" }
 * レスポンス:  { "reply": "回答文" } または { "error": "エラーメッセージ" }
 */

declare(strict_types=1);

// どのオリジン(埋め込み先サイト)からでも呼べるようにする
// （本番でウィジェットを複数サイトに配布する場合は、許可オリジンを絞ることを推奨）
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/site_content.php';

function respond(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['error' => 'このエンドポイントはPOSTのみ対応しています。']);
}

$rawInput = file_get_contents('php://input');
$input = json_decode((string)$rawInput, true);

if (!is_array($input) || !isset($input['message']) || trim((string)$input['message']) === '') {
    respond(['error' => '質問内容が空です。']);
}

$userMessage = trim((string)$input['message']);

if (mb_strlen($userMessage, 'UTF-8') > MAX_MESSAGE_LENGTH) {
    respond(['error' => '質問は' . MAX_MESSAGE_LENGTH . '文字以内で入力してください。']);
}

if (GEMINI_API_KEY === '' || GEMINI_API_KEY === 'ここにAPIキーを入力してください') {
    respond(['error' => 'config.php にGemini APIキーが設定されていません。']);
}

// モデルIDのサニタイズ・形式チェック（表示名の誤入力やコピペ時の改行混入対策）
$safeModel = trim((string)GEMINI_MODEL);
$safeModel = preg_replace('/[\x00-\x1F\x7F]/u', '', $safeModel);
if ($safeModel === '') {
    respond(['error' => 'config.php の GEMINI_MODEL が空です。']);
}
if (!preg_match('/^[a-z0-9.\-]+$/', $safeModel)) {
    respond([
        'error' => 'config.php の GEMINI_MODEL「' . $safeModel . '」はモデルIDの形式ではありません。'
            . 'AI Studio画面の表示名ではなく、小文字・数字・ハイフンのみのモデルID'
            . '（例: gemini-3.1-flash-lite）を指定してください。',
    ]);
}

$endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . $safeModel . ':generateContent';

/**
 * Gemini APIを1回呼び出す共通関数。
 * $tools に ['google_search' => new stdClass()] を渡すと検索グラウンディングを有効化できる。
 */
function call_gemini(string $endpoint, string $apiKey, string $systemInstructionText, string $userMessage, array $tools = []): array
{
    $requestBody = [
        'system_instruction' => [
            'parts' => [
                ['text' => $systemInstructionText],
            ],
        ],
        'contents' => [
            [
                'role' => 'user',
                'parts' => [
                    ['text' => $userMessage],
                ],
            ],
        ],
    ];
    if (!empty($tools)) {
        $requestBody['tools'] = $tools;
    }

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS => json_encode($requestBody, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 30,
    ]);

    $responseRaw = curl_exec($ch);
    $curlErrno = curl_errno($ch);
    $curlError = curl_error($ch);
    $httpStatus = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlErrno !== 0) {
        return ['error' => '通信エラーが発生しました: ' . $curlError . '（送信先URL: ' . $endpoint . '）'];
    }

    $responseData = json_decode((string)$responseRaw, true);

    if ($httpStatus === 429) {
        return ['error' => '現在、Gemini APIの利用上限に達しています。しばらく時間をおいてから再度お試しください。'];
    }
    if ($httpStatus !== 200 || !is_array($responseData)) {
        $detail = is_array($responseData) && isset($responseData['error']['message'])
            ? $responseData['error']['message']
            : ('HTTPステータス ' . $httpStatus);
        return ['error' => '情報を取得できませんでした（' . $detail . '）'];
    }

    $replyText = $responseData['candidates'][0]['content']['parts'][0]['text'] ?? null;
    if ($replyText === null) {
        $finishReason = $responseData['candidates'][0]['finishReason'] ?? '不明';
        return ['error' => '回答を生成できませんでした（finishReason: ' . $finishReason . '）'];
    }

    return ['reply' => trim($replyText), 'raw' => $responseData];
}

/**
 * Wikipedia日本語版を直接検索する。
 * Gemini側の検索グラウンディングはモデルやクォータの状況に左右されやすいため、
 * 引用URLの取得はこちらに頼らず、質問文をそのままWikipedia検索APIに投げて
 * 確実に候補記事を探す（本番システムのapi.phpと同じ考え方）。
 * 見つからない場合や通信エラーの場合はnullを返す。
 */
function search_wikipedia_ja(string $query): ?array
{
    $apiUrl = 'https://ja.wikipedia.org/w/api.php?action=query&list=search&format=json'
        . '&srsearch=' . urlencode($query) . '&srlimit=1&utf8=1';

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['User-Agent: widget-demo-bot/1.0 (embeddable chatbot widget demo)'],
    ]);
    $result = curl_exec($ch);
    $errno = curl_errno($ch);
    curl_close($ch);

    if ($errno || $result === false) {
        return null;
    }

    $data = json_decode((string)$result, true);
    $hits = $data['query']['search'] ?? [];
    if (empty($hits)) {
        return null;
    }

    $title = $hits[0]['title'] ?? '';
    if ($title === '') {
        return null;
    }

    return [
        'title' => $title,
        'url' => 'https://ja.wikipedia.org/wiki/' . rawurlencode(str_replace(' ', '_', $title)),
    ];
}

// --- ① まずサイト内容(9ページ)だけで回答させる ---
$systemInstructionText = SYSTEM_INSTRUCTION . "\n" . SITE_CONTENT;
$primary = call_gemini($endpoint, GEMINI_API_KEY, $systemInstructionText, $userMessage);

if (isset($primary['error'])) {
    respond(['error' => $primary['error']]);
}

$debug = ['fallback_triggered' => false];

// 「見つかりませんでした」という言葉さえ含まれていれば拾う（文言の完全一致に依存しない）
if (str_contains($primary['reply'], '見つかりませんでした')) {
    $debug['fallback_triggered'] = true;

    // --- ② サイト内容に無い場合、Gemini自身の知識で簡潔に回答させつつ、 ---
    //     引用URLは検索グラウンディングに頼らず、Wikipedia検索APIを直接呼んで取得する。
    //     （Google検索グラウンディングは別枠の少ないクォータで管理されており、
    //       今回のテストでも上限に達してしまったため、本番システム(api.php)で
    //       既に採用している「PHP側から直接Wikipedia検索APIを呼ぶ」方式に統一した）
    $searchInstruction = 'あなたはWEBサイトの案内AIです。次の質問について、知っている範囲で'
        . '簡潔に日本語で回答してください。分からない場合は、分からない旨を答えてください。';
    $fallback = call_gemini($endpoint, GEMINI_API_KEY, $searchInstruction, $userMessage);

    if (isset($fallback['error'])) {
        respond([
            'reply' => $primary['reply'] . "\n（AIによる補足回答の生成中にエラーが発生しました: " . $fallback['error'] . "）",
            'debug' => $debug,
        ]);
    }

    $reply = $fallback['reply'];
    $wikiHit = search_wikipedia_ja($userMessage);
    $debug['wikipedia_hit'] = $wikiHit['title'] ?? null;

    if ($wikiHit !== null) {
        $reply .= "\n（HP外からの参照：" . $wikiHit['url'] . "）";
    }

    respond(['reply' => $reply, 'debug' => $debug]);
}

respond(['reply' => $primary['reply'], 'debug' => $debug]);
