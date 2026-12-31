import { appUrl } from './api';

type FontFaceEntry = { family_key: string; src: string; format: string; weight_from: number; weight_to: number; style: 'normal' | 'italic' };

type FontTheme = { css_family: string; custom_faces: FontFaceEntry[] };

export async function applyFontTheme(): Promise<void> {
  try {
    const response = await fetch(appUrl('/api/public/font-theme'), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
    if (!response.ok) return;
    const theme = await response.json() as FontTheme;
    const safeFamily = /^[A-Za-z0-9 _-]{1,120}$/.test(theme.css_family) ? theme.css_family : 'Arad';
    document.documentElement.style.setProperty('--app-font-family', JSON.stringify(safeFamily));

    const rules = (theme.custom_faces || []).filter(face =>
      /^custom_[a-f0-9]{16}$/.test(face.family_key)
      && /^\/fonts\/custom\/[0-9A-HJKMNP-TV-Z]{26}\.(woff2|woff|ttf|otf)$/.test(face.src)
      && ['woff2', 'woff', 'opentype', 'truetype'].includes(face.format)
      && Number.isInteger(face.weight_from) && Number.isInteger(face.weight_to)
      && face.weight_from >= 100 && face.weight_to <= 900 && face.weight_from <= face.weight_to
      && ['normal', 'italic'].includes(face.style),
    ).map(face => `@font-face{font-family:"${face.family_key}";src:url("${appUrl(face.src)}") format("${face.format}");font-style:${face.style};font-weight:${face.weight_from === face.weight_to ? face.weight_from : `${face.weight_from} ${face.weight_to}`};font-display:swap;}`);
    let style = document.getElementById('schoolyar-custom-font-faces') as HTMLStyleElement | null;
    if (!style) { style = document.createElement('style'); style.id = 'schoolyar-custom-font-faces'; document.head.appendChild(style); }
    style.textContent = rules.join('\n');
  } catch {
    // Local bundled Arad remains the safe offline default if the settings endpoint is unavailable.
  }
}
