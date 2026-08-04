/**
 * widget.js
 * 埋め込み用AIチャットボットウィジェット。
 * 各ページに以下の1行を追加するだけで、右端の「AIに相談」タブ＋
 * チャットドロワーが自動的に挿入される（CSSも自前で注入するので追加のCSS読み込みは不要）。
 *
 *   <script src="widget.js"></script>
 *
 * APIのURLを変えたい場合は data-api 属性で指定できる:
 *   <script src="widget.js" data-api="https://example.com/api.php"></script>
 */
(function () {
  'use strict';

  var CURRENT_SCRIPT = document.currentScript;
  var API_URL = (CURRENT_SCRIPT && CURRENT_SCRIPT.getAttribute('data-api')) || 'api.php';

  var STYLE_TEXT = [
    '.nsw-tab{position:fixed;right:0;top:50%;transform:translateY(-50%);z-index:2147483000;',
    'background:#16233a;color:#fff;border:none;padding:18px 10px;border-radius:12px 0 0 12px;',
    'cursor:pointer;box-shadow:-4px 4px 16px rgba(0,0,0,.25);font-family:inherit;}',
    '.nsw-tab span{writing-mode:vertical-rl;text-orientation:upright;letter-spacing:.15em;',
    'font-size:13.5px;font-weight:700;}',
    '.nsw-tab:hover{background:#223257;}',
    '.nsw-backdrop{position:fixed;inset:0;background:rgba(15,20,30,.4);opacity:0;pointer-events:none;',
    'transition:opacity .25s ease;z-index:2147483001;}',
    '.nsw-backdrop.nsw-open{opacity:1;pointer-events:auto;}',
    '.nsw-drawer{position:fixed;top:0;right:0;height:100vh;height:100dvh;width:min(400px,100vw);',
    'background:#fff;box-shadow:-20px 0 40px -20px rgba(0,0,0,.35);transform:translateX(100%);',
    'transition:transform .28s ease;z-index:2147483002;display:flex;flex-direction:column;',
    'font-family:"Noto Sans JP","Hiragino Kaku Gothic ProN","Yu Gothic",Meiryo,system-ui,sans-serif;}',
    '.nsw-drawer.nsw-open{transform:translateX(0);}',
    '.nsw-header{background:#16233a;color:#fff;padding:16px 18px;display:flex;align-items:center;',
    'justify-content:space-between;gap:12px;flex-shrink:0;}',
    '.nsw-header-title{font-size:13.5px;font-weight:700;margin:0;}',
    '.nsw-header-sub{font-size:11px;color:rgba(255,255,255,.65);margin:2px 0 0;}',
    '.nsw-close{background:rgba(255,255,255,.14);color:#fff;border:none;width:30px;height:30px;',
    'border-radius:8px;font-size:18px;line-height:1;cursor:pointer;flex-shrink:0;}',
    '.nsw-close:hover{background:rgba(255,255,255,.26);}',
    '.nsw-log{flex:1;overflow-y:auto;padding:18px;background:#f5f6f8;display:flex;',
    'flex-direction:column;gap:12px;}',
    '.nsw-msg{display:flex;}',
    '.nsw-msg.nsw-ai{justify-content:flex-start;}',
    '.nsw-msg.nsw-user{justify-content:flex-end;}',
    '.nsw-bubble{max-width:85%;padding:11px 13px;border-radius:14px;font-size:13.5px;',
    'line-height:1.7;white-space:pre-wrap;word-break:break-word;}',
    '.nsw-ai .nsw-bubble{background:#eef1f5;border:1px solid #e2e5ea;color:#1a1f29;',
    'border-bottom-left-radius:4px;}',
    '.nsw-user .nsw-bubble{background:#16233a;color:#fff;border-bottom-right-radius:4px;}',
    '.nsw-bubble.nsw-error{background:#fbeae8;border-color:#f0c6c1;color:#c4453b;}',
    '.nsw-bubble.nsw-pending{color:#6b7280;font-style:italic;}',
    '.nsw-cite{display:inline-block;margin-top:6px;margin-right:6px;padding:3px 10px;',
    'border-radius:999px;background:#eaf1fe;color:#2f6fe4;font-size:11px;',
    'font-family:Consolas,monospace;word-break:break-all;text-decoration:none;cursor:pointer;}',
    '.nsw-cite:hover{text-decoration:underline;}',
    '.nsw-cite-external{background:#fef3e2;color:#b5620a;}',
    '.nsw-form{display:flex;gap:8px;padding:14px 16px;border-top:1px solid #e2e5ea;',
    'background:#fff;flex-shrink:0;}',
    '.nsw-input{flex:1;padding:11px 13px;border-radius:12px;border:1px solid #e2e5ea;',
    'font-size:14px;font-family:inherit;outline:none;min-width:0;}',
    '.nsw-input:focus{border-color:#2f6fe4;box-shadow:0 0 0 3px #eaf1fe;}',
    '.nsw-send{padding:0 18px;border:none;border-radius:12px;background:#2f6fe4;color:#fff;',
    'font-size:14px;font-weight:700;cursor:pointer;font-family:inherit;flex-shrink:0;}',
    '.nsw-send:disabled{opacity:.6;cursor:not-allowed;}',
    '@media (max-width:480px){.nsw-drawer{width:100vw;}.nsw-tab{padding:14px 8px;}',
    '.nsw-tab span{font-size:12px;}}'
  ].join('');

  var URL_LINE_PATTERN = /^[（(]\s*URL\s*[:：]\s*(.+?)\s*[）)]$/;
  var EXTERNAL_LINE_PATTERN = /^[（(]\s*HP外からの参照\s*[:：]\s*(.+?)\s*[）)]$/;
  var SAFE_URL_PATTERN = /^https?:\/\//i;

  function injectStyle() {
    var style = document.createElement('style');
    style.setAttribute('data-nsw', 'true');
    style.textContent = STYLE_TEXT;
    document.head.appendChild(style);
  }

  function buildMarkup() {
    var tab = document.createElement('button');
    tab.type = 'button';
    tab.className = 'nsw-tab';
    tab.setAttribute('aria-haspopup', 'true');
    tab.setAttribute('aria-expanded', 'false');
    tab.innerHTML = '<span>AIに相談</span>';

    var backdrop = document.createElement('div');
    backdrop.className = 'nsw-backdrop';

    var drawer = document.createElement('aside');
    drawer.className = 'nsw-drawer';
    drawer.setAttribute('aria-hidden', 'true');
    drawer.innerHTML =
      '<div class="nsw-header">' +
        '<div>' +
          '<p class="nsw-header-title">AIアシスタント</p>' +
          '<p class="nsw-header-sub">サイト内の情報をもとにお答えします</p>' +
        '</div>' +
        '<button type="button" class="nsw-close" aria-label="閉じる">&times;</button>' +
      '</div>' +
      '<div class="nsw-log"></div>' +
      '<form class="nsw-form">' +
        '<input type="text" class="nsw-input" maxlength="100" placeholder="例：最新のお知らせを教えて" autocomplete="off" />' +
        '<button type="submit" class="nsw-send">送信</button>' +
      '</form>';

    document.body.appendChild(tab);
    document.body.appendChild(backdrop);
    document.body.appendChild(drawer);

    return { tab: tab, backdrop: backdrop, drawer: drawer };
  }

  function appendMessage(logEl, role, text, opts) {
    opts = opts || {};
    var wrapper = document.createElement('div');
    wrapper.className = 'nsw-msg nsw-' + role;

    var bubble = document.createElement('div');
    bubble.className = 'nsw-bubble';
    if (opts.isError) bubble.classList.add('nsw-error');
    if (opts.isPending) bubble.classList.add('nsw-pending');

    var lines = String(text).split('\n').filter(function (l) { return l.trim() !== ''; });
    if (lines.length === 0) {
      bubble.appendChild(document.createTextNode(text));
    } else {
      lines.forEach(function (line) {
        var trimmed = line.trim();
        var match = trimmed.match(URL_LINE_PATTERN);
        var extMatch = trimmed.match(EXTERNAL_LINE_PATTERN);
        if (extMatch && SAFE_URL_PATTERN.test(extMatch[1])) {
          var extTag = document.createElement('a');
          extTag.className = 'nsw-cite nsw-cite-external';
          extTag.href = extMatch[1];
          extTag.target = '_blank';
          extTag.rel = 'noopener noreferrer';
          extTag.textContent = 'HP外からの参照: ' + extMatch[1];
          bubble.appendChild(extTag);
        } else if (match && SAFE_URL_PATTERN.test(match[1])) {
          var tag = document.createElement('a');
          tag.className = 'nsw-cite';
          tag.href = match[1];
          tag.target = '_blank';
          tag.rel = 'noopener noreferrer';
          tag.textContent = '参照: ' + match[1];
          bubble.appendChild(tag);
        } else {
          var p = document.createElement('div');
          p.textContent = line;
          bubble.appendChild(p);
        }
      });
    }

    wrapper.appendChild(bubble);
    logEl.appendChild(wrapper);
    logEl.scrollTop = logEl.scrollHeight;
    return wrapper;
  }

  function init() {
    injectStyle();
    var els = buildMarkup();
    var tab = els.tab, backdrop = els.backdrop, drawer = els.drawer;
    var logEl = drawer.querySelector('.nsw-log');
    var form = drawer.querySelector('.nsw-form');
    var input = drawer.querySelector('.nsw-input');
    var sendBtn = drawer.querySelector('.nsw-send');
    var closeBtn = drawer.querySelector('.nsw-close');

    appendMessage(logEl, 'ai', 'ご質問をどうぞ。このサイトに掲載されている情報をもとにお答えします。');

    function openDrawer() {
      drawer.classList.add('nsw-open');
      backdrop.classList.add('nsw-open');
      drawer.setAttribute('aria-hidden', 'false');
      tab.setAttribute('aria-expanded', 'true');
      input.focus();
    }
    function closeDrawer() {
      drawer.classList.remove('nsw-open');
      backdrop.classList.remove('nsw-open');
      drawer.setAttribute('aria-hidden', 'true');
      tab.setAttribute('aria-expanded', 'false');
    }
    tab.addEventListener('click', function () {
      if (drawer.classList.contains('nsw-open')) closeDrawer(); else openDrawer();
    });
    closeBtn.addEventListener('click', closeDrawer);
    backdrop.addEventListener('click', closeDrawer);
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && drawer.classList.contains('nsw-open')) closeDrawer();
    });

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var message = input.value.trim();
      if (!message) return;

      appendMessage(logEl, 'user', message);
      input.value = '';
      input.disabled = true;
      sendBtn.disabled = true;

      var pendingNode = appendMessage(logEl, 'ai', '回答を生成しています…', { isPending: true });

      fetch(API_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ message: message })
      })
        .then(function (r) { return r.json(); })
        .then(function (data) {
          pendingNode.remove();
          if (data.debug) {
            console.log('[AIウィジェット debug]', data.debug);
          }
          if (data.error) {
            appendMessage(logEl, 'ai', data.error, { isError: true });
          } else {
            appendMessage(logEl, 'ai', data.reply || '(空の応答でした)');
          }
        })
        .catch(function () {
          pendingNode.remove();
          appendMessage(logEl, 'ai', '通信エラーが発生しました。しばらくしてから再度お試しください。', { isError: true });
        })
        .finally(function () {
          input.disabled = false;
          sendBtn.disabled = false;
          input.focus();
        });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
