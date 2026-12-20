/*! pw-eye v1 - show/hide eye button for every password field (Appspedia). No dependencies.
 *  Include once per page: <script src="/path/pw-eye.js" defer></script>
 *  Skip a field with data-no-eye. Fields added later (popups, JS forms) are picked up too. */
(function () {
  if (window.__pwEye) return; window.__pwEye = 1;
  var EYE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
  var EYE_OFF = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><path d="M14.12 14.12a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>';
  var css = '.pw-eye-wrap{position:relative!important;display:block;min-width:0}' +
    '.pw-eye-wrap.pw-eye-inline{display:inline-block;vertical-align:middle}' +
    '.pw-eye-wrap>input.pw-eye-input{padding-right:42px!important;width:100%;box-sizing:border-box}' +
    '.pw-eye-btn{position:absolute;top:0;bottom:0;right:2px;width:40px;margin:0;padding:0;border:0;background:transparent;box-shadow:none;' +
    'display:flex;align-items:center;justify-content:center;cursor:pointer;color:#6b7280;z-index:5;line-height:1;' +
    '-webkit-tap-highlight-color:transparent;-webkit-appearance:none;appearance:none;min-height:0;min-width:0}' +
    '.pw-eye-btn:hover{color:#111827}.pw-eye-btn:focus{outline:none}.pw-eye-btn:focus-visible{outline:2px solid #2563eb;outline-offset:-4px;border-radius:6px}' +
    '.pw-eye-btn svg{width:20px;height:20px;display:block;pointer-events:none}' +
    '.pw-eye-host>.pw-eye-btn{height:auto}.pw-eye-wrap:has(.is-invalid)~.invalid-feedback{display:block}' +
    '.pw-eye-wrap>input.pw-eye-input.is-invalid,.pw-eye-wrap>input.pw-eye-input.is-valid{background-position:right 44px center!important}' +
    'input.pw-eye-input::-ms-reveal,input.pw-eye-input::-ms-clear{display:none}' +
    '@media (prefers-color-scheme:dark){.pw-dark .pw-eye-btn{color:#9ca3af}}';

  function addStyle() {
    if (document.getElementById('pw-eye-css')) return;
    var s = document.createElement('style'); s.id = 'pw-eye-css'; s.textContent = css;
    (document.head || document.documentElement).appendChild(s);
  }

  function enhance(input) {
    if (!input || input.__pwEye || input.hasAttribute('data-no-eye') || input.hasAttribute('data-pw-toggle')) return;
    if ((input.getAttribute('type') || '').toLowerCase() !== 'password') return;
    input.__pwEye = 1;
    var parent = input.parentNode; if (!parent) return;
    var cs = window.getComputedStyle(input);
    var pcs = window.getComputedStyle(parent);
    // Bootstrap floating labels (and any parent marked data-pw-eye-host) keep their layout: the button goes into the parent
    if ((parent.classList && parent.classList.contains('form-floating')) || (parent.hasAttribute && parent.hasAttribute('data-pw-eye-host'))) {
      if (pcs.position === 'static') parent.style.position = 'relative';
      parent.classList.add('pw-eye-wrap', 'pw-eye-host');
      input.classList.add('pw-eye-input');
      return addButton(input, parent);
    }
    var wrap = document.createElement('span');
    wrap.className = 'pw-eye-wrap';
    // keep the field's own layout: flex children, inline fields and fixed widths
    if (pcs.display.indexOf('flex') !== -1 || pcs.display.indexOf('grid') !== -1) {
      wrap.style.flex = cs.flex; wrap.style.alignSelf = cs.alignSelf;
      if (cs.flexGrow !== '0') wrap.style.width = '1%';
    } else if (cs.display.indexOf('inline') === 0 && input.offsetWidth && parent.clientWidth && input.offsetWidth < parent.clientWidth * 0.9) {
      wrap.className += ' pw-eye-inline';
      wrap.style.width = input.offsetWidth + 'px';
    }
    wrap.style.marginTop = cs.marginTop; wrap.style.marginBottom = cs.marginBottom;
    wrap.style.marginLeft = cs.marginLeft; wrap.style.marginRight = cs.marginRight;
    input.style.marginTop = input.style.marginBottom = input.style.marginLeft = input.style.marginRight = '0';
    parent.insertBefore(wrap, input);
    wrap.appendChild(input);
    input.classList.add('pw-eye-input');
    addButton(input, wrap);
  }

  function addButton(input, wrap) {
    var btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'pw-eye-btn'; btn.tabIndex = 0;
    btn.setAttribute('aria-label', 'Show password'); btn.setAttribute('title', 'Show password');
    btn.innerHTML = EYE;
    // don't steal focus from the field on mobile (keeps the keyboard open)
    btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
    btn.addEventListener('click', function (e) {
      e.preventDefault(); e.stopPropagation();
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.innerHTML = show ? EYE_OFF : EYE;
      var label = show ? 'Hide password' : 'Show password';
      btn.setAttribute('aria-label', label); btn.setAttribute('title', label);
      btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    });
    wrap.appendChild(btn);

    // always send/save as a password field so browsers keep offering to save it
    if (input.form && !input.form.__pwEye) {
      input.form.__pwEye = 1;
      input.form.addEventListener('submit', function () { hideAll(this); }, true);
    }
  }

  function hideAll(root) {
    var list = root.querySelectorAll('input.pw-eye-input');
    for (var i = 0; i < list.length; i++) {
      if (list[i].type !== 'password') {
        list[i].type = 'password';
        var b = list[i].parentNode.querySelector('.pw-eye-btn');
        if (b) { b.innerHTML = EYE; b.setAttribute('aria-label', 'Show password'); b.setAttribute('title', 'Show password'); b.setAttribute('aria-pressed', 'false'); }
      }
    }
  }

  function scan(root) {
    var list = (root || document).querySelectorAll('input[type="password"]');
    for (var i = 0; i < list.length; i++) enhance(list[i]);
  }

  function start() {
    addStyle(); scan(document);
    if (window.MutationObserver) {
      var queued = false;
      new MutationObserver(function () {
        if (queued) return; queued = true;
        (window.requestAnimationFrame || setTimeout)(function () { queued = false; scan(document); });
      }).observe(document.documentElement, { childList: true, subtree: true });
    }
  }
  window.pwEyeScan = scan;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
