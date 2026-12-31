export type Branding = {
  app_name?: string;
  tagline?: string;
  logo_url?: string;
  favicon_url?: string;
  primary_color?: string;
  accent_color?: string;
  font_family?: string;
  login_title?: string;
  footer_text?: string;
};

type TextMap = Record<string, string>;

let overrides: TextMap = {};
const originalText = new WeakMap<Text, string>();
const lastTextReplacement = new WeakMap<Text, string>();
const originalAttributes = new WeakMap<Element, Map<string, string>>();
const lastAttributeReplacement = new WeakMap<Element, Map<string, string>>();
let observer: MutationObserver | null = null;
let activeBranding: Branding = {};

function normalized(value: string): string {
  return value.replace(/\s+/g, ' ').trim();
}

function translated(value: string): string {
  return overrides[normalized(value)] ?? value;
}

function excludedTextNode(node: Text): boolean {
  const parent = node.parentElement;
  if (!parent) return true;
  if (parent.closest('script,style,textarea,pre,code,[data-no-custom-text]')) return true;
  if (parent.closest('[data-customization-tools]')) return true;
  return false;
}

function applyText(node: Text): void {
  if (excludedTextNode(node)) return;
  const current = node.nodeValue ?? '';
  const previousOutput = lastTextReplacement.get(node);
  const source = originalText.has(node) && previousOutput === current
    ? originalText.get(node)!
    : current;
  originalText.set(node, source);
  const edge = source.match(/^(\s*)([\s\S]*?)(\s*)$/);
  if (!edge) return;
  const replacement = translated(edge[2]);
  const next = `${edge[1]}${replacement}${edge[3]}`;
  if (next !== current) {
    lastTextReplacement.set(node, next);
    node.nodeValue = next;
  } else {
    lastTextReplacement.set(node, current);
  }
}

function applyAttribute(element: Element, name: string): void {
  if (element.closest('[data-customization-tools]') || element.closest('[data-no-custom-text]')) return;
  const current = element.getAttribute(name);
  if (current === null) return;
  const sources = originalAttributes.get(element) ?? new Map<string, string>();
  const previousOutputs = lastAttributeReplacement.get(element) ?? new Map<string, string>();
  const source = sources.has(name) && previousOutputs.get(name) === current ? sources.get(name)! : current;
  sources.set(name, source);
  originalAttributes.set(element, sources);
  const replacement = translated(source);
  if (replacement !== current) {
    previousOutputs.set(name, replacement);
    element.setAttribute(name, replacement);
  } else {
    previousOutputs.set(name, current);
  }
  lastAttributeReplacement.set(element, previousOutputs);
}

function walk(root: Node): void {
  if (root.nodeType === Node.TEXT_NODE) {
    applyText(root as Text);
    return;
  }
  if (root.nodeType !== Node.ELEMENT_NODE && root.nodeType !== Node.DOCUMENT_NODE) return;
  const element = root as Element;
  if (element instanceof Element) {
    for (const attr of ['placeholder', 'title', 'aria-label', 'alt']) applyAttribute(element, attr);
  }
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  let node = walker.nextNode();
  while (node) {
    applyText(node as Text);
    node = walker.nextNode();
  }
  if (root instanceof Element) {
    root.querySelectorAll('[placeholder],[title],[aria-label],[alt]').forEach((child) => {
      for (const attr of ['placeholder', 'title', 'aria-label', 'alt']) applyAttribute(child, attr);
    });
  }
}

export function setTextOverrides(next: TextMap): void {
  overrides = Object.fromEntries(Object.entries(next).map(([key, value]) => [normalized(key), String(value)]));
  const root = document.getElementById('root');
  if (root) walk(root);
}

export function getSourceText(node: Text): string {
  const current = node.nodeValue ?? '';
  return originalText.has(node) && lastTextReplacement.get(node) === current
    ? originalText.get(node)!
    : current;
}

export function startTextObserver(): void {
  if (observer || !('MutationObserver' in window)) return;
  const root = document.getElementById('root');
  if (!root) return;
  walk(root);
  observer = new MutationObserver((records) => {
    for (const record of records) {
      if (record.type === 'characterData' && record.target.nodeType === Node.TEXT_NODE) {
        applyText(record.target as Text);
      }
      for (const node of Array.from(record.addedNodes)) walk(node);
      if (record.type === 'attributes' && record.target instanceof Element && record.attributeName) {
        applyAttribute(record.target, record.attributeName);
      }
      if (activeBranding.app_name && (record.type === 'characterData' || record.addedNodes.length > 0)) {
        applyBranding(activeBranding);
      }
    }
  });
  observer.observe(root, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['placeholder', 'title', 'aria-label', 'alt'] });
}

export function applyBranding(branding: Branding): void {
  activeBranding = branding;
  const root = document.documentElement;
  if (branding.primary_color && /^#[0-9a-f]{6}$/i.test(branding.primary_color)) {
    root.style.setProperty('--brand-primary', branding.primary_color);
  }
  if (branding.accent_color && /^#[0-9a-f]{6}$/i.test(branding.accent_color)) {
    root.style.setProperty('--brand-accent', branding.accent_color);
  }
  if (branding.font_family && /^[A-Za-z0-9 _-]{1,80}$/.test(branding.font_family)) {
    root.style.setProperty('--app-font-family', `"${branding.font_family}"`);
  }
  const appName = branding.app_name?.trim();
  if (appName) {
    document.title = appName;
    document.querySelectorAll('.brand strong,.auth-brand b').forEach((node) => { if (node.textContent !== appName) node.textContent = appName; });
  }
  const tagline = branding.tagline;
  if (tagline) document.querySelectorAll('.brand small,.auth-brand small').forEach((node) => { if (node.textContent !== tagline) node.textContent = tagline; });
  const loginTitle = branding.login_title;
  if (loginTitle) document.querySelectorAll('.auth-box h1').forEach((node) => { if (node.textContent !== loginTitle) node.textContent = loginTitle; });
  const footerText = branding.footer_text;
  if (footerText) document.querySelectorAll('.auth-footer').forEach((node) => { if (node.textContent !== footerText) node.textContent = footerText; });
  const logo = branding.logo_url?.trim();
  document.querySelectorAll('.brand-mark,.art-mark').forEach((node) => {
    const element = node as HTMLElement;
    if (logo && logo.startsWith('/') && !logo.startsWith('//')) {
      element.style.backgroundImage = `url("${logo.replace(/["\\]/g, '')}")`;
      element.style.backgroundSize = 'cover';
      element.style.backgroundPosition = 'center';
      element.style.color = 'transparent';
    } else {
      element.style.removeProperty('background-image');
      element.style.removeProperty('color');
    }
  });
  const favicon = branding.favicon_url?.trim();
  if (favicon && favicon.startsWith('/') && !favicon.startsWith('//')) {
    let link = document.querySelector<HTMLLinkElement>('link[rel="icon"]');
    if (!link) {
      link = document.createElement('link');
      link.rel = 'icon';
      document.head.appendChild(link);
    }
    link.href = favicon;
  }
}
