<?php
/**
 * config.php
 * Gemini API に関する設定ファイル。
 *
 * APIキーは Google AI Studio (https://aistudio.google.com/apikey) で発行できます。
 */

// ▼▼▼ ここにAPIキーを貼り付けてください ▼▼▼
define('GEMINI_API_KEY', 'あなたのAPIキー');
// ▲▲▲ ここまで ▲▲▲

// 使用するモデルIDを指定してください（AI Studio画面の表示名ではありません）。
// モデルIDは小文字・数字・ハイフンのみで構成されます。
//   OK例: gemini-2.5-flash / gemini-3.1-flash-lite
//   NG例: Gemini 3.1 Flash Lite（画面上の表示名。そのままではURLに使えません）
define('GEMINI_MODEL', 'gemini-3.1-flash-lite');

// 質問文の最大文字数
define('MAX_MESSAGE_LENGTH', 100);
