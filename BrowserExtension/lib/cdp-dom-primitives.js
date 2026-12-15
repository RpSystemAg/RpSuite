// CDP binds this to a resolved node. Isolated-world recovery supports only
// read-only observation of the main document or an exact, unique CSS match.
export function cdpBoundDomPrimitive(action, args = {}) {
  let root = this;
  if (!root?.nodeType) {
    if (!['dom_snapshot', 'extract_text', 'page_snapshot'].includes(action)) return { ok: false, error: 'observation_read_required' };
    if (!['interactive', 'complete'].includes(document.readyState)) return { ok: false, error: 'observation_document_loading' };
    root = document;
    if (args.selector) {
      let matches;
      try { matches = document.querySelectorAll(args.selector); }
      catch { return { ok: false, error: 'observation_css_invalid' }; }
      if (matches.length !== 1) return { ok: false, error: matches.length ? 'observation_css_ambiguous' : 'observation_css_unconfirmed' };
      root = matches[0];
    }
  }
  const doc = root.nodeType === 9 ? root : root.ownerDocument;
  const win = doc.defaultView;
  const state = (element) => {
    const value = 'value' in element ? String(element.value ?? '') : String(element.textContent ?? '');
    return { supported: true, value, valueLength: value.length,
      tag: String(element.tagName || '').toLowerCase(), inputType: String(element.type || '').toLowerCase(),
      checked: 'checked' in element ? Boolean(element.checked) : (['true','false'].includes(element.getAttribute?.('aria-checked')) ? element.getAttribute('aria-checked') === 'true' : null),
      selectedValues: element.options ? Array.from(element.selectedOptions).map(option => String(option.value)) : null,
      active: doc.activeElement === element, disabled: Boolean(element.disabled) || element.getAttribute?.('aria-disabled') === 'true',
      ariaExpanded: element.getAttribute?.('aria-expanded'), ariaPressed: element.getAttribute?.('aria-pressed'),
      ariaSelected: element.getAttribute?.('aria-selected') };
  };
  if (!root.isConnected && root.nodeType !== 9) return { ok: false, error: 'semantic_target_stale' };
  if (action === 'selector_condition') {
    let matches;
    try { matches = doc.querySelectorAll(args.selector); }
    catch { return { ok: false, error: 'browser_wait_invalid_selector' }; }
    if (matches.length > 1) return { ok: false, error: 'browser_wait_ambiguous_selector' };
    const target = matches[0];
    if (!target) return { ok: true, matched: args.condition === 'hidden', presence: 'absent' };
    const style = win.getComputedStyle(target);
    const visible = style.visibility === 'visible' && target.getClientRects().length > 0
      && (typeof target.checkVisibility !== 'function' || target.checkVisibility({ opacityProperty: true, visibilityProperty: true }));
    const presence = visible ? 'visible' : 'hidden';
    if (args.condition === 'hidden') return { ok: true, matched: !visible, presence };
    const normalize = text => String(text).replace(/\s+/gu, ' ').trim();
    const text = visible && typeof target.innerText === 'string' ? target.innerText : '';
    return { ok: true, matched: visible && normalize(text.slice(0, 16384)).includes(args.expectedText), presence };
  }
  if (action === 'scroll_container') {
    let matches;
    try { matches = doc.querySelectorAll(args.selector); }
    catch { return { ok: false, error: 'container_scroll_invalid_selector' }; }
    if (matches.length !== 1) return { ok: false, error: matches.length ? 'container_scroll_ambiguous' : 'container_scroll_target_missing' };
    const target = matches[0];
    if (target === doc.scrollingElement || target === doc.documentElement || target === doc.body
      || target.clientWidth <= 0 || target.clientHeight <= 0) {
      return { ok: false, error: 'container_scroll_target_invalid' };
    }
    const read = () => ({ left: target.scrollLeft, top: target.scrollTop });
    const before = read();
    const viewport = { left: win.scrollX, top: win.scrollY };
    const requested = { left: args.left ?? before.left, top: args.top ?? before.top };
    win.Element.prototype.scrollTo.call(target, { ...requested, behavior: 'instant' });
    const after = read();
    const viewportUnchanged = viewport.left === win.scrollX && viewport.top === win.scrollY;
    const offsetsMatched = Math.abs(after.left - requested.left) <= 1 && Math.abs(after.top - requested.top) <= 1;
    return { ok: true, executed: true, before, after, requested, viewportUnchanged, offsetsMatched,
      moved: before.left !== after.left || before.top !== after.top, coordinateSpace: 'container_css_pixel' };
  }
  if (action === 'inspect_node') {
    if (root.nodeType !== 1) return { ok: false, error: 'inspection_element_required' };
    const properties = ['display', 'visibility', 'opacity', 'z-index', 'pointer-events', 'position', 'color', 'font-size'];
    const requested = args.properties?.length ? args.properties : properties;
    if (requested.length > properties.length || requested.some(property => !properties.includes(property))) {
      return { ok: false, error: 'node_inspection_style_property_invalid', message: 'Select a supported node inspection style property.' };
    }

    const rectData = rect => ({ x: rect.x, y: rect.y, width: rect.width, height: rect.height });
    const clientRects = win.Element.prototype.getClientRects.call(root);
    const maxFragments = 32;
    const style = win.getComputedStyle(root);
    const getAttribute = name => win.Element.prototype.getAttribute.call(root, name);
    const states = {};
    for (const name of ['aria-expanded', 'aria-disabled', 'aria-hidden', 'aria-checked', 'aria-selected', 'aria-pressed', 'aria-current', 'aria-invalid', 'aria-required', 'aria-readonly', 'aria-busy']) {
      const value = getAttribute(name);
      if (value !== null) states[name] = value.slice(0, 64);
    }
    const relationships = {};
    const referenceLimit = 12;
    const sourceRoot = win.Node.prototype.getRootNode.call(root);
    for (const name of ['aria-labelledby', 'aria-describedby', 'aria-controls', 'aria-owns', 'aria-activedescendant', 'aria-details', 'aria-errormessage', 'aria-flowto']) {
      const raw = getAttribute(name);
      if (raw === null) continue;
      const bounded = raw.slice(0, 2048);
      const tokens = bounded.matchAll(/[^\t\n\f\r ]+/g);
      const ids = [];
      for (const token of tokens) {
        const end = token.index + token[0].length;
        if (end === bounded.length && raw.length > end && !/[\t\n\f\r ]/.test(raw[end])) break;
        ids.push(token[0]);
        if (ids.length > referenceLimit) break;
      }
      relationships[name] = {
        references: ids.slice(0, referenceLimit).map(id => ({
          id: id.slice(0, 128),
          resolvedInTreeScope: Boolean(sourceRoot.getElementById?.(id)),
          ...(id.length > 128 ? { idTruncated: true } : {}),
        })),
        truncated: raw.length > 2048 || ids.length > referenceLimit,
      };
    }

    const checkable = root instanceof win.HTMLInputElement && ['checkbox', 'radio'].includes(root.type);
    const option = root instanceof win.HTMLOptionElement;
    const select = root instanceof win.HTMLSelectElement;
    const label = getAttribute('aria-label');
    return {
      ok: true, matched: true,
      layout: {
        coordinateSpace: 'frame_css_viewport',
        bounds: rectData(win.Element.prototype.getBoundingClientRect.call(root)),
        fragments: Array.from({ length: Math.min(clientRects.length, maxFragments) }, (_, index) => rectData(clientRects[index])),
        fragmentCount: clientRects.length, truncated: clientRects.length > maxFragments,
      },
      aria: { role: getAttribute('role')?.slice(0, 128) ?? null, label: label?.slice(0, 256) ?? null,
        labelTruncated: (label?.length ?? 0) > 256, states, relationships },
      styles: Object.fromEntries(requested.map(name => [name, style.getPropertyValue(name)])),
      controlState: {
        checked: checkable ? root.checked : null,
        indeterminate: checkable && root.type === 'checkbox' ? root.indeterminate : null,
        selected: option ? root.selected : null,
        selectedIndex: select ? root.selectedIndex : null,
        disabled: win.Element.prototype.matches.call(root, ':is(button, input, select, textarea, option, optgroup, fieldset)')
          ? win.Element.prototype.matches.call(root, ':disabled') : null,
      },
    };
  }
  const metadata = { ok: true, url: doc.location.href, title: doc.title };
  if (action === 'file_state') {
    if (String(root.tagName).toLowerCase() !== 'input' || root.type !== 'file') return { ok: false, error: 'file_input_required' };
    return { ...metadata, disabled: Boolean(root.disabled), multiple: Boolean(root.multiple), files: Array.from(root.files || []).map(file => ({ name: file.name, size: file.size, type: file.type })) };
  }
  if (action === 'stability') {
    // Sample on the rendering clock, not a polling interval that can alias a
    // moving target. Timeout covers throttled/background rendering as well.
    return new Promise(resolve => {
      let frame = 0, timer = 0, fallbackTimer = 0, fallbackTick = 0;
      let anchor = null, anchorAt = 0, stableSamples = 0, observedFrames = 0, done = false;
      let fallbackSamples = 0, fallbackAnchor = null, fallbackStart = 0;
      const finish = (stable, reason, clock = 'animation_frame') => {
        if (done) return;
        done = true;
        win.clearTimeout(timer); win.clearTimeout(fallbackTimer); win.clearTimeout(fallbackTick);
        if (typeof win.cancelAnimationFrame === 'function') win.cancelAnimationFrame(frame);
        resolve({ ...metadata, stable, samples: clock === 'bounded_timer' ? fallbackSamples : stableSamples, observedFrames, reason, clock });
      };
      const geometry = () => {
        if (!root.isConnected || !root.getBoundingClientRect) return null;
        const rect = root.getBoundingClientRect();
        const values = [rect.x, rect.y, rect.width, rect.height];
        return values.every(Number.isFinite) && rect.width > 0 && rect.height > 0 ? values : null;
      };
      const same = (a,b) => a && b && a.every((value,i) => Math.abs(value-b[i]) <= 0.5);
      const scheduleFrame = () => {
        if (typeof win.requestAnimationFrame === 'function') {
          try { frame = win.requestAnimationFrame(sample); } catch { /* bounded fallback still requires proof */ }
        }
      };
      const sample = time => {
        if (done) return;
        const current = geometry();
        if (!current) return finish(false,'target_detached_or_empty');
        observedFrames++;
        if (!same(current,anchor)) { anchor=current; anchorAt=time; stableSamples=0; }
        else stableSamples++;
        if (stableSamples >= 6 && time - anchorAt >= 90) return finish(true,'geometry_stable');
        scheduleFrame();
      };
      // A stalled rendering clock is not evidence of stable geometry. Only a
      // visible, animation-free document can qualify via an independent,
      // irregular sequence of timed geometry samples. The native action still
      // re-resolves the backend node and verifies the event-receiving hit point.
      const delays = [31,47,53,29,61,43];
      const fallback = () => {
        if (done || observedFrames >= 2 || doc.visibilityState !== 'visible' || typeof doc.getAnimations !== 'function') return;
        let active;
        try { active = doc.getAnimations().some(animation => animation.pending || animation.playState === 'running'); }
        catch { return; }
        if (active) return;
        const current = geometry();
        if (!current) return finish(false,'target_detached_or_empty');
        if (!fallbackAnchor) { fallbackAnchor=current; fallbackStart=win.performance.now(); }
        else if (!same(current,fallbackAnchor)) return;
        fallbackSamples++;
        if (fallbackSamples >= 7 && win.performance.now()-fallbackStart >= 180) return finish(true,'geometry_stable_timer_fallback','bounded_timer');
        if (fallbackSamples <= delays.length) fallbackTick=win.setTimeout(fallback,delays[fallbackSamples-1]);
      };
      timer = win.setTimeout(() => finish(false, observedFrames < 2 ? 'render_clock_unavailable' : 'geometry_did_not_settle'),2500);
      fallbackTimer=win.setTimeout(fallback,500);
      scheduleFrame();
    });
  }
  if (action === 'effect_state') {
    // Bounded structural readback. No observer, page-runtime or injected state.
    // Raw form values never leave the page; only a consistency fingerprint does.
    let hash = 2166136261, chars = 0, nodes = 0, complete = true;
    const mix = value => {
      const text = String(value ?? '');
      if (chars + text.length > 500000) { complete = false; return; }
      chars += text.length;
      for (let i = 0; i < text.length; i++) hash = Math.imul(hash ^ text.charCodeAt(i), 16777619);
      hash = Math.imul(hash ^ 0, 16777619);
    };
    const stack = [doc.documentElement];
    while (stack.length && complete) {
      const node = stack.pop();
      if (node?.nodeType === 1 && (args.excludedElementIds || []).includes(node.id)) continue;
      if (!node || ++nodes > 20000) { complete = false; break; }
      mix(node.nodeName);
      if (node.nodeType === 3) mix(node.nodeValue);
      for (const attr of Array.from(node.attributes || [])) { mix(attr.name); mix(attr.value); }
      if ('value' in node) mix(node.value);
      if ('checked' in node) mix(node.checked);
      if (node.shadowRoot) stack.push(node.shadowRoot);
      for (let i = node.childNodes.length - 1; i >= 0; i--) stack.push(node.childNodes[i]);
    }
    return { ...metadata, fingerprint: String(hash >>> 0) + ':' + chars + ':' + nodes, complete };
  }
  if (action === 'read_value') return { ...metadata, ...state(root) };
  if (action === 'ready') return { ...metadata, ready: ['interactive', 'complete'].includes(doc.readyState) };
  if (action === 'computed_styles') {
    const style = win.getComputedStyle(root);
    const properties = args.properties?.length ? args.properties : ['display', 'visibility', 'position', 'color', 'background-color', 'font-size', 'width', 'height'];
    return { ...metadata, matched: true, styles: Object.fromEntries(properties.map(name => [name, style.getPropertyValue(name)])) };
  }
  if (action === 'select_text') {
    const expected = String(args.selectionText ?? args.text ?? '');
    if (!expected || expected.length > 10000) return { ok: false, error: 'selection_text_required' };
    if (root.disabled || root.type === 'password') return { ok: false, error: 'selection_target_invalid' };
    const form = ['INPUT','TEXTAREA'].includes(root.tagName);
    const text = form ? String(root.value ?? '') : String(root.textContent ?? '');
    const start = text.indexOf(expected), end = start + expected.length;
    if (start < 0) return { ok: false, error: 'selection_text_not_found' };
    if (text.indexOf(expected, start + 1) >= 0) return { ok: false, error: 'selection_text_ambiguous' };
    let selected = '';
    if (form) {
      if (!['text','search','url','tel','password','textarea'].includes(String(root.type || ''))) return { ok: false, error: 'selection_target_invalid' };
      root.setSelectionRange(start, end);
      selected = String(root.value).slice(root.selectionStart, root.selectionEnd);
    } else {
      const walker = doc.createTreeWalker(root, win.NodeFilter.SHOW_TEXT);
      let offset = 0, a = null, b = null, node;
      while ((node = walker.nextNode())) {
        const last = offset + node.textContent.length;
        if (!a && start >= offset && start < last) a = [node, start - offset];
        if (a && end > offset && end <= last) { b = [node, end - offset]; break; }
        offset = last;
      }
      if (!a || !b) return { ok: false, error: 'selection_range_unavailable' };
      const range = doc.createRange();range.setStart(...a);range.setEnd(...b);
      const selection = win.getSelection();selection.removeAllRanges();selection.addRange(range);selected = selection.toString();
    }
    const verified = selected === expected;
    return { ...metadata, matched: true, executed: true, mutated: true, verified, selectedText: selected, selection: { start, end }, do_not_repeat_mutation: !verified };
  }
  if (action === 'select') {
    if (root.tagName !== 'SELECT') return { ok: false, error: 'select_target_invalid' };
    if (root.disabled) return { ok: false, error: 'element_disabled' };
    const values = Array.isArray(args.value) ? args.value.map(String) : [String(args.value)];
    if (!root.multiple && values.length > 1) return { ok: false, error: 'select_multiple_not_supported' };
    const options = Array.from(root.options);
    const matched = values.map(value => options.filter(option => option.value === value || option.label === value));
    if (matched.some(rows => rows.length !== 1 || rows[0].disabled || rows[0].parentElement?.disabled)) return { ok: false, error: 'select_option_unavailable_or_ambiguous' };
    const selected = new Set(matched.map(rows => rows[0]));
    for (const option of options) option.selected = selected.has(option);
    root.dispatchEvent(new win.Event('input', { bubbles: true }));
    root.dispatchEvent(new win.Event('change', { bubbles: true }));
    const after = state(root);
    const expected = Array.from(selected).map(option => option.value).sort();
    const verified = JSON.stringify(after.selectedValues.slice().sort()) === JSON.stringify(expected);
    return { ...metadata, matched: true, executed: true, verified, after, do_not_repeat_mutation: !verified };
  }
  if (action === 'blur') {
    root.blur();
    return { ...metadata, matched: true, executed: true, after: state(root), verified: doc.activeElement !== root };
  }
  if (action === 'fill') {
    if (root.disabled || root.readOnly) return { ok: false, error: 'element_not_editable' };
    const next = (args.append ? String(root.value ?? root.textContent ?? '') : '') + String(args.value ?? '');
    if (root.isContentEditable) root.textContent = next;
    else {
      const proto = root.tagName === 'TEXTAREA' ? win.HTMLTextAreaElement.prototype : win.HTMLInputElement.prototype;
      const setter = Object.getOwnPropertyDescriptor(proto, 'value')?.set;
      if (!setter || !['INPUT', 'TEXTAREA'].includes(root.tagName)) return { ok: false, error: 'element_not_editable' };
      setter.call(root, next);
    }
    root.dispatchEvent(new win.InputEvent('input', { bubbles: true, inputType: 'insertText', data: String(args.value ?? '') }));
    root.dispatchEvent(new win.Event('change', { bubbles: true }));
    const after = state(root);
    return { ...metadata, matched: true, executed: true, after, verified: after.value === next };
  }
  if (action === 'accessibility_scan') {
    const issues = [];
    const scan = scope => {
      for (const element of scope.querySelectorAll('*')) {
        if (element.shadowRoot) scan(element.shadowRoot);
        const rect = element.getBoundingClientRect(), style = win.getComputedStyle(element);
        if (!rect.width || !rect.height || style.display === 'none' || style.visibility === 'hidden') continue;
        if (element.tagName === 'IMG' && !element.hasAttribute('alt')) issues.push({ type: 'image_missing_alt' });
        if (['INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName) && element.type !== 'hidden') {
          const labelledBy = String(element.getAttribute('aria-labelledby') || '').split(/\s+/).some(id => doc.getElementById(id)?.textContent?.trim());
          if (!element.labels?.length && !element.getAttribute('aria-label') && !labelledBy && !element.title) issues.push({ type: 'control_missing_label', tag: element.tagName.toLowerCase() });
        }
      }
    };
    scan(root);
    return { ...metadata, issues: issues.slice(0, 1000), count: issues.length, complete: issues.length <= 1000 };
  }
  if (action === 'dom_snapshot') {
    // Read-only structural projection. Never clone custom elements, inject
    // nodes, serialize raw scripts/form values or return arbitrary attributes.
    const source = root.nodeType === 9 ? root.documentElement : root;
    const excluded = new Set(['script', 'style', 'noscript', 'template', 'object', 'embed']);
    const voidTags = new Set(['area','base','br','col','hr','img','input','link','meta','param','source','track','wbr']);
    const allowed = new Set(['id','class','name','role','type','title','alt','lang','dir','rel','target','width','height','loading','method','autocomplete','property','charset','hidden','disabled','readonly','required','multiple','for','scope','colspan','rowspan']);
    const urls = new Set(['href','src','action','poster']);
    const escape = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    const sensitive = /password|passwd|passcode|otp|verification|token|secret|csrf|xsrf|nonce|credential|api[-_]?key/i;
    const safeUrl = raw => {
      try {
        const parsed = new win.URL(raw, doc.baseURI);
        return ['http:','https:'].includes(parsed.protocol) ? parsed.origin + parsed.pathname : '';
      } catch { return ''; }
    };
    const pieces = [];
    let chars = 0, visited = 0;
    const emit = value => {
      chars += value.length;
      if (chars > 2_000_000) return false;
      pieces.push(value);
      return true;
    };
    // Visit siblings one at a time: the work stack is bounded by depth.
    const stack = [{node: source, omitText: false, depth: 0}];
    while (stack.length) {
      const row = stack.pop();
      if (row.close) { if (!emit('</' + row.close + '>')) break; continue; }
      const node = row.node;
      if (!node) continue;
      if (row.followSibling && node.nextSibling) stack.push({...row,node:node.nextSibling});
      if (++visited > 50000 || row.depth > 256) return {ok:false,error:'dom_snapshot_source_limit_exceeded',message:'Use a narrower selector or the paginated structure view.'};
      if (node.nodeType === 3) {
        if (!row.omitText && !emit(escape(node.nodeValue || ''))) break;
        continue;
      }
      if (node.nodeType !== 1) continue; // omit comments and other hidden data
      const tag = String(node.localName || '').toLowerCase();
      if (!/^[a-z][a-z0-9:-]*$/.test(tag) || excluded.has(tag)) continue;
      const marker = ['name','id','autocomplete'].map(attr => node.getAttribute(attr) || '').join(' ');
      const omitText = row.omitText || sensitive.test(marker) || node.hasAttribute('contenteditable')
        || node.hasAttribute('hidden') || ['textarea','option'].includes(tag);
      let head = '<' + tag;
      for (const attr of node.attributes) {
        const key = attr.name.toLowerCase();
        if (sensitive.test(key) || /^on/i.test(key)) continue;
        let value = attr.value;
        if (urls.has(key)) { value = safeUrl(value); if (!value) continue; }
        else if (!allowed.has(key) && !/^aria-[a-z][a-z0-9-]*$/.test(key)) continue;
        if (value.length > 4096) value = value.slice(0,4096) + '[TRUNCATED]';
        head += ' ' + key + '="' + escape(value) + '"';
      }
      if (!emit(head + '>')) break;
      if (!voidTags.has(tag)) {
        stack.push({close:tag});
        if (node.firstChild) stack.push({node:node.firstChild,omitText,depth:row.depth+1,followSibling:true});
      }
    }
    if (chars > 2_000_000) return {ok:false,error:'dom_snapshot_source_limit_exceeded',message:'Use a narrower selector or the paginated structure view.'};
    return { ...metadata, sourceText: pieces.join(''), sourceKey:'html', scriptsOmitted:true, formValuesOmitted:true,
      sanitizedProjection:true, urlQueryAndFragmentOmitted:true, attributePolicy:'structural_allowlist', sourceNodeCount:visited };
  }
  if (['extract_text', 'page_snapshot'].includes(action)) {
    const element = root.nodeType === 9 ? (root.body || root.documentElement) : root;
    return { ...metadata, sourceText: String(element.innerText || element.textContent || ''), sourceKey: 'text', matched: true };
  }
  return { ok: false, error: 'contract_dom_action_missing' };
}
