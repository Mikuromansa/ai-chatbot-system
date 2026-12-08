<?php
/**
 * config.php
 * Gemini API に関する設定ファイル。
 *
 * 【改修】APIキーをこのファイルに直接書かない。
 *   以前はここにキーを貼り付ける作りだったため、ファイルや .git が漏れるとキーも漏れた。
 *   AWS では EC2 の起動時に Secrets Manager からキーを取り出し、
 *   PHP の環境変数 GEMINI_API_KEY として渡す（キーはコードにも GitHub にも残らない）。
 */

/** 環境変数を読む。未設定なら既定値を返す */
function env_or(string $name, string $default = ''): string
{
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
}

// APIキー（Secrets Manager 由来の環境変数）
define('GEMINI_API_KEY', env_or('GEMINI_API_KEY'));

// 使用するモデルID（小文字・数字・ハイフンのみ。AI Studio 画面の表示名ではない）
define('GEMINI_MODEL', env_or('GEMINI_MODEL', 'gemini-3.1-flash-lite'));

// 質問文の最大文字数
define('MAX_MESSAGE_LENGTH', 100);

// 【改修】debug 情報を応答に含めるか（既定は OFF。Parameter Store の設定で切り替える）
define('APP_DEBUG', env_or('APP_DEBUG', '0') === '1');

// 【改修】API を呼んでよい埋め込み先サイト（カンマ区切り）。空なら同じサイトからのみ
define('ALLOWED_ORIGINS', array_values(array_filter(array_map('trim', explode(',', env_or('ALLOWED_ORIGINS'))))));

// 【改修】サーバーから通信してよい相手（URL の許可リスト）。これ以外へは送信しない
define('ALLOWED_HOSTS', [
    'generativelanguage.googleapis.com',
    'ja.wikipedia.org',
]);
