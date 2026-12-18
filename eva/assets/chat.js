/*!
 * Eva - Crypto Evangelist Hub chat widget (vanilla JS, no dependencies).
 *
 * Embed:
 *   <script>window.RP_CHAT_ENDPOINT = "https://cryptoevangelist.ai/eva/chat.php";</script>
 *   <script src="https://cryptoevangelist.ai/eva/assets/chat.js" defer></script>
 *
 * Optional: window.RP_CHAT_CONFIG = { title, subtitle, chips, whatsappUrl, ... } before the script tag.
 * This file contains NO secrets. The Groq key lives only on the server.
 */
(function () {
  'use strict';

  if (window.__rpEvaLoaded) { return; }
  window.__rpEvaLoaded = true;

  /* ---------- locate this script (for default endpoint + css path) ---------- */
  var script = document.currentScript;
  if (!script) {
    var all = document.getElementsByTagName('script');
    for (var i = all.length - 1; i >= 0; i--) {
      if (/assets\/chat\.js/.test(all[i].src)) { script = all[i]; break; }
    }
  }
  var scriptSrc = (script && script.src) || '';
  var baseDir = scriptSrc.replace(/[^\/]*$/, '');              // .../eva/assets/
  var version = (scriptSrc.match(/[?&]v=([\w.-]+)/) || [])[1];
  var endpoint = window.RP_CHAT_ENDPOINT || (baseDir ? baseDir.replace(/assets\/$/, '') + 'chat.php' : '');
  var cssUrl = window.RP_CHAT_CSS || (baseDir + 'chat.css' + (version ? '?v=' + version : ''));

  if (!endpoint) {
    if (window.console) { console.error('[Eva] Set window.RP_CHAT_ENDPOINT before loading chat.js'); }
    return;
  }

  /* ---------- settings ---------- */
  var defaults = {
    title: 'Eva',
    subtitle: 'Crypto Evangelist Hub support',
    whatsappUrl: 'https://wa.me/2348110554568',
    whatsappLabel: 'Chat with Crypto Evangelist Hub support on WhatsApp',
    showWhatsappHeader: false, // WhatsApp is only offered when Eva cannot answer; set true to show it in the header
    storageKey: 'rpEvaChat.v1',
    maxLength: 1000,
    historyLimit: 12,
    storedLimit: 40,
    timeoutMs: 35000,
    welcome: 'Hello, I am Eva, the Crypto Evangelist Hub assistant. I can help with courses, your account and login, enrolment, quizzes, certificates, jobs and opportunities, and fixing common problems. What would you like help with?',
    footer: 'Eva is an AI assistant. Never share your password or verification codes. Please confirm important details with support.',
    chips: [
      { label: 'What courses are available?', text: 'What courses are available on Crypto Evangelist Hub?' },
      { label: 'I forgot my password', text: 'I forgot my password. What should I do?' },
      { label: 'How do I get my certificate?', text: 'How do I get my certificate?' },
      { label: 'Speak to support', text: 'I would like to speak to the support team.' }
    ]
  };
  var C = defaults;
  if (window.RP_CHAT_CONFIG && typeof window.RP_CHAT_CONFIG === 'object') {
    C = {};
    for (var k in defaults) { C[k] = defaults[k]; }
    for (var k2 in window.RP_CHAT_CONFIG) { C[k2] = window.RP_CHAT_CONFIG[k2]; }
  }

  /* ---------- tiny DOM helpers ---------- */
  function h(tag, props, children) {
    var el = document.createElement(tag);
    if (props) {
      for (var p in props) {
        if (p === 'class') { el.className = props[p]; }
        else if (p === 'text') { el.textContent = props[p]; }
        else { el.setAttribute(p, props[p]); }
      }
    }
    (children || []).forEach(function (c) { if (c) { el.appendChild(c); } });
    return el;
  }

  var SVG_NS = 'http://www.w3.org/2000/svg';
  var ICONS = {
    chat: ['M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z'],
    down: ['M6 9l6 6 6-6'],
    refresh: ['M1 4v6h6', 'M3.51 15a9 9 0 1 0 2.13-9.36L1 10'],
    send: ['M22 2L11 13', 'M22 2l-7 20-4-9-9-4 20-7z'],
    phone: ['M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z'],
    clipboard: ['M9 2h6a1 1 0 0 1 1 1v2H8V3a1 1 0 0 1 1-1z', 'M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2', 'M8 12h8M8 16h5']
  };
  function icon(name) {
    var svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    ICONS[name].forEach(function (d) {
      var p = document.createElementNS(SVG_NS, 'path');
      p.setAttribute('d', d);
      svg.appendChild(p);
    });
    return svg;
  }

  /* ---------- safe text formatting (builds DOM nodes from plain text only) ---------- */
  var URL_RE = /https?:\/\/[^\s<>"')\]]+/g;

  function linkify(parent, text) {
    var last = 0, m;
    URL_RE.lastIndex = 0;
    while ((m = URL_RE.exec(text)) !== null) {
      var url = m[0], trail = '';
      while (url && '.,;:!?'.indexOf(url.charAt(url.length - 1)) !== -1) {
        trail = url.charAt(url.length - 1) + trail;
        url = url.slice(0, -1);
      }
      if (m.index > last) { parent.appendChild(document.createTextNode(text.slice(last, m.index))); }
      parent.appendChild(h('a', { href: url, target: '_blank', rel: 'noopener noreferrer', text: url }));
      if (trail) { parent.appendChild(document.createTextNode(trail)); }
      last = m.index + m[0].length;
    }
    if (last < text.length) { parent.appendChild(document.createTextNode(text.slice(last))); }
  }

  function formatInto(container, text) {
    var para = [], list = null;
    function flushPara() {
      if (!para.length) { return; }
      var p = h('p');
      para.forEach(function (line, idx) {
        if (idx) { p.appendChild(h('br')); }
        linkify(p, line);
      });
      container.appendChild(p);
      para = [];
    }
    String(text).split('\n').forEach(function (line) {
      var li = /^\s*[-•*]\s+(.*)$/.exec(line);
      if (li) {
        flushPara();
        if (!list) { list = h('ul'); container.appendChild(list); }
        var item = h('li');
        linkify(item, li[1]);
        list.appendChild(item);
      } else if (line.replace(/\s+/g, '') === '') {
        flushPara();
        list = null;
      } else {
        list = null;
        para.push(line);
      }
    });
    flushPara();
  }

  /* ---------- state (kept for the browser tab only) ---------- */
  var state = { messages: [], open: false };
  var busy = false;

  function load() {
    try {
      var raw = window.sessionStorage.getItem(C.storageKey);
      if (!raw) { return; }
      var s = JSON.parse(raw);
      if (s && Array.isArray(s.messages)) {
        state.messages = s.messages.filter(function (m) {
          return m && (m.role === 'user' || m.role === 'assistant') && typeof m.content === 'string';
        }).slice(-C.storedLimit);
        state.open = !!s.open;
      }
    } catch (e) { /* storage unavailable: chat still works */ }
  }
  function save() {
    try {
      window.sessionStorage.setItem(C.storageKey, JSON.stringify({
        messages: state.messages.slice(-C.storedLimit),
        open: state.open
      }));
    } catch (e) { /* ignore */ }
  }

  /* ---------- build the widget inside a Shadow DOM ---------- */
  var host = document.createElement('div');
  host.id = 'rp-eva-host';
  var shadow = host.attachShadow ? host.attachShadow({ mode: 'open' }) : host;

  var cssLink = h('link', { rel: 'stylesheet', href: cssUrl });
  var root = h('div', { class: 'rp-root', 'data-open': 'false' });

  var launcher = h('button', { class: 'rp-launcher', type: 'button', 'aria-label': 'Open chat with Eva', 'aria-expanded': 'false' },
    [icon('chat'), h('span', { text: 'Ask Eva' })]);

  var btnWa = h('a', { class: 'rp-btn rp-wa', href: C.whatsappUrl, target: '_blank', rel: 'noopener noreferrer', 'aria-label': C.whatsappLabel, title: 'WhatsApp' }, [icon('phone')]);
  var btnNew = h('button', { class: 'rp-btn', type: 'button', 'aria-label': 'Start a new chat', title: 'New chat' }, [icon('refresh')]);
  var btnClose = h('button', { class: 'rp-btn', type: 'button', 'aria-label': 'Minimise chat', title: 'Minimise' }, [icon('down')]);

  var header = h('div', { class: 'rp-header' }, [
    h('div', { class: 'rp-mark', 'aria-hidden': 'true', text: 'E' }),
    h('div', { class: 'rp-titles' }, [
      h('p', { class: 'rp-title', text: C.title }),
      h('p', { class: 'rp-sub', text: C.subtitle })
    ]),
    h('div', { class: 'rp-head-actions' }, (C.showWhatsappHeader ? [btnWa] : []).concat([btnNew, btnClose]))
  ]);

  var log = h('div', { class: 'rp-log', role: 'log', 'aria-live': 'polite', 'aria-label': 'Conversation with Eva' });
  var chipsBox = h('div', { class: 'rp-chips' });
  var textarea = h('textarea', {
    class: 'rp-textarea', rows: '1', maxlength: String(C.maxLength),
    placeholder: 'Type your question', 'aria-label': 'Your message', enterkeyhint: 'send'
  });
  var sendBtn = h('button', { class: 'rp-send', type: 'submit', 'aria-label': 'Send message' }, [icon('send')]);
  var form = h('form', { class: 'rp-composer', autocomplete: 'off' }, [textarea, sendBtn]);
  var foot = h('div', { class: 'rp-foot', text: C.footer });

  var panel = h('section', { class: 'rp-panel', role: 'dialog', 'aria-label': 'Chat with Eva' },
    [header, log, chipsBox, form, foot]);

  root.appendChild(panel);
  root.appendChild(launcher);
  shadow.appendChild(cssLink);
  shadow.appendChild(root);

  /* ---------- rendering ---------- */
  function scrollToBottom() { log.scrollTop = log.scrollHeight; }

  function actionEl(a) {
    if (!a || typeof a.url !== 'string' || !/^https?:\/\//i.test(a.url)) { return null; }
    var cls = 'rp-action' + (a.type === 'whatsapp' ? ' rp-action-wa' : '');
    var ic = a.type === 'whatsapp' ? 'phone' : 'clipboard';
    return h('a', { class: cls, href: a.url, target: '_blank', rel: 'noopener noreferrer' },
      [icon(ic), h('span', { text: String(a.label || 'Open') })]);
  }

  function addMessage(role, content, actions, opts) {
    opts = opts || {};
    var wrap = h('div', { class: 'rp-msg ' + (role === 'user' ? 'rp-user' : 'rp-bot') + (opts.error ? ' rp-error' : '') });
    var bubble = h('div', { class: 'rp-bubble' });
    formatInto(bubble, content);
    wrap.appendChild(bubble);

    var buttons = [];
    (actions || []).forEach(function (a) { var el = actionEl(a); if (el) { buttons.push(el); } });
    if (opts.retry) {
      var retry = h('button', { class: 'rp-action', type: 'button' }, [icon('refresh'), h('span', { text: 'Try again' })]);
      retry.addEventListener('click', function () {
        wrap.parentNode && wrap.parentNode.removeChild(wrap);
        requestReply();
      });
      buttons.unshift(retry);
    }
    if (buttons.length) {
      var box = h('div', { class: 'rp-actions' }, buttons);
      wrap.appendChild(box);
    }
    log.appendChild(wrap);
    scrollToBottom();
    return wrap;
  }

  var typingEl = null;
  function showTyping() {
    hideTyping();
    typingEl = h('div', { class: 'rp-msg rp-bot rp-typing', role: 'status', 'aria-label': 'Eva is typing' },
      [h('div', { class: 'rp-bubble' }, [h('span', { class: 'rp-dot' }), h('span', { class: 'rp-dot' }), h('span', { class: 'rp-dot' })])]);
    log.appendChild(typingEl);
    scrollToBottom();
  }
  function hideTyping() {
    if (typingEl && typingEl.parentNode) { typingEl.parentNode.removeChild(typingEl); }
    typingEl = null;
  }

  function renderAll() {
    log.textContent = '';
    addMessage('assistant', C.welcome);
    state.messages.forEach(function (m) { addMessage(m.role, m.content, m.actions); });
    chipsBox.hidden = state.messages.length > 0;
  }

  function renderChips() {
    chipsBox.textContent = '';
    (C.chips || []).forEach(function (c) {
      var b = h('button', { class: 'rp-chip', type: 'button', text: c.label });
      b.addEventListener('click', function () { submit(c.text || c.label); });
      chipsBox.appendChild(b);
    });
  }

  function setBusy(v) {
    busy = v;
    textarea.disabled = v;
    sendBtn.disabled = v;
    form.setAttribute('aria-busy', v ? 'true' : 'false');
  }

  /* ---------- talking to the PHP API ---------- */
  var GENERIC_ERROR = 'Sorry, I could not respond just now. Please try again, or contact Crypto Evangelist Hub support on WhatsApp.';
  var WA_ACTION = [{ type: 'whatsapp', label: 'Chat on WhatsApp', url: C.whatsappUrl }];

  function showFailure(message, actions) {
    addMessage('assistant', message || GENERIC_ERROR, (actions && actions.length) ? actions : WA_ACTION, { error: true, retry: true });
  }

  function requestReply() {
    setBusy(true);
    showTyping();

    var payload = {
      messages: state.messages.slice(-C.historyLimit).map(function (m) { return { role: m.role, content: m.content }; })
    };
    var ctrl = window.AbortController ? new AbortController() : null;
    var timer = setTimeout(function () { if (ctrl) { ctrl.abort(); } }, C.timeoutMs);

    fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
      credentials: 'omit',
      signal: ctrl ? ctrl.signal : undefined
    })
      .then(function (res) {
        return res.json().then(function (j) { return j; }, function () { return null; });
      })
      .then(function (json) {
        clearTimeout(timer);
        hideTyping();
        if (json && json.ok && typeof json.reply === 'string' && json.reply) {
          var actions = Array.isArray(json.actions) ? json.actions : [];
          state.messages.push({ role: 'assistant', content: json.reply, actions: actions });
          save();
          addMessage('assistant', json.reply, actions);
        } else {
          showFailure(json && json.error && json.error.message, json && json.actions);
        }
      })
      .catch(function () {
        clearTimeout(timer);
        hideTyping();
        showFailure(window.navigator && window.navigator.onLine === false
          ? 'You appear to be offline. Check your connection, then try again.'
          : 'Eva is taking too long to respond. Please try again, or contact Crypto Evangelist Hub support on WhatsApp.');
      })
      .then(function () {
        setBusy(false);
        if (state.open) { textarea.focus(); }
      });
  }

  function submit(text) {
    text = String(text || '').replace(/^\s+|\s+$/g, '');
    if (!text || busy) { return; }
    if (text.length > C.maxLength) { text = text.slice(0, C.maxLength); }
    chipsBox.hidden = true;
    state.messages.push({ role: 'user', content: text });
    save();
    addMessage('user', text);
    textarea.value = '';
    autosize();
    if (!state.open) { openChat(); }
    requestReply();
  }

  /* ---------- open / close / reset ---------- */
  function openChat() {
    state.open = true;
    root.setAttribute('data-open', 'true');
    launcher.setAttribute('aria-expanded', 'true');
    save();
    scrollToBottom();
    setTimeout(function () { textarea.focus(); }, 30);
  }
  function closeChat() {
    state.open = false;
    root.setAttribute('data-open', 'false');
    launcher.setAttribute('aria-expanded', 'false');
    save();
    launcher.focus();
  }
  function resetChat() {
    if (state.messages.length && window.confirm && !window.confirm('Start a new chat? This clears the current conversation.')) { return; }
    state.messages = [];
    save();
    renderAll();
    textarea.focus();
  }

  function autosize() {
    textarea.style.height = 'auto';
    textarea.style.height = Math.min(120, textarea.scrollHeight) + 'px';
  }

  /* ---------- events ---------- */
  launcher.addEventListener('click', openChat);
  btnClose.addEventListener('click', closeChat);
  btnNew.addEventListener('click', resetChat);
  form.addEventListener('submit', function (e) { e.preventDefault(); submit(textarea.value); });
  textarea.addEventListener('input', autosize);
  textarea.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
      e.preventDefault();
      submit(textarea.value);
    }
  });
  panel.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') { closeChat(); }
  });

  /* ---------- start ---------- */
  function start() {
    load();
    renderChips();
    renderAll();
    document.body.appendChild(host);
    if (state.open) {
      root.setAttribute('data-open', 'true');
      launcher.setAttribute('aria-expanded', 'true');
      scrollToBottom();
    }
  }

  if (document.body) { start(); }
  else { document.addEventListener('DOMContentLoaded', start); }

  // Small public API so the website can open Eva from its own buttons: window.RPEva.open()
  window.RPEva = { open: openChat, close: closeChat, send: submit };
})();
