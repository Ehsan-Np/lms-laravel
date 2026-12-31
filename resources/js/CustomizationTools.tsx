import { FormEvent, useEffect, useMemo, useState } from 'react';
import { api, session } from './api';
import { getSourceText } from './customizationRuntime';
import { refreshCustomization } from './customizationClient';

type Branding = {
  app_name: string;
  tagline: string;
  logo_url: string;
  favicon_url: string;
  primary_color: string;
  accent_color: string;
  font_family: string;
  login_title: string;
  footer_text: string;
};

const blankBrand: Branding = {
  app_name: '', tagline: '', logo_url: '', favicon_url: '', primary_color: '#2463eb',
  accent_color: '#19a1a8', font_family: 'Vazirmatn', login_title: '', footer_text: '',
};

export default function CustomizationTools() {
  const [auth, setAuth] = useState(() => session());
  const [open, setOpen] = useState(false);
  const [editingText, setEditingText] = useState(false);
  const [tab, setTab] = useState<'brand' | 'texts'>('brand');
  const [scope, setScope] = useState<'platform' | 'tenant'>('tenant');
  const [source, setSource] = useState('');
  const [replacement, setReplacement] = useState('');
  const [brand, setBrand] = useState<Branding>(blankBrand);
  const [busy, setBusy] = useState(false);
  const [notice, setNotice] = useState('');

  const role = auth.role || '';
  const isPlatform = role === 'platform_admin';
  const canCustomize = Boolean(auth.token) && (isPlatform || ['organization_admin', 'school_manager'].includes(role));
  const hasTenant = Boolean(auth.organizationId);
  const brandingEndpoint = useMemo(() => scope === 'platform' ? '/platform/customization' : '/admin/customization', [scope]);

  useEffect(() => {
    const refresh = () => {
      setAuth(session());
      setEditingText(false);
      setOpen(false);
      void refreshCustomization();
    };
    window.addEventListener('schoolyar:customization-context-changed', refresh);
    return () => window.removeEventListener('schoolyar:customization-context-changed', refresh);
  }, []);

  useEffect(() => {
    if (!editingText) return;
    const onClick = (event: MouseEvent) => {
      const target = event.target;
      if (!(target instanceof Element) || target.closest('[data-customization-tools]')) return;
      const root = document.getElementById('root');
      if (!root || !root.contains(target)) return;
      event.preventDefault();
      event.stopImmediatePropagation();
      const walker = document.createTreeWalker(target, NodeFilter.SHOW_TEXT);
      let node = walker.nextNode() as Text | null;
      while (node && !node.nodeValue?.trim()) node = walker.nextNode() as Text | null;
      if (!node) return;
      const original = getSourceText(node).trim();
      if (!original) return;
      setSource(original);
      setReplacement(node.nodeValue?.trim() === original ? '' : (node.nodeValue || '').trim());
      setTab('texts');
      setOpen(true);
    };
    document.addEventListener('click', onClick, true);
    return () => document.removeEventListener('click', onClick, true);
  }, [editingText]);

  useEffect(() => {
    if (!canCustomize || !open || tab !== 'brand') return;
    let cancelled = false;
    void api<any>(brandingEndpoint).then((payload) => {
      if (!cancelled) setBrand({ ...blankBrand, ...(payload.branding || {}) });
    }).catch((error) => { if (!cancelled) setNotice(error?.message || 'دریافت تنظیمات برند انجام نشد.'); });
    return () => { cancelled = true; };
  }, [canCustomize, open, tab, brandingEndpoint]);

  if (!canCustomize) return null;

  const saveText = async (event: FormEvent) => {
    event.preventDefault();
    if (!source.trim()) return;
    setBusy(true);
    setNotice('');
    try {
      const endpoint = scope === 'platform' ? '/platform/customization/texts' : '/admin/customization/texts';
      await api(endpoint, { method: 'PUT', body: JSON.stringify({ source_text: source, replacement_text: replacement, locale: 'fa' }) });
      await refreshCustomization();
      setNotice(replacement.trim() ? 'متن ذخیره شد.' : 'شخصی‌سازی این متن حذف شد.');
      setEditingText(false);
    } catch (error: any) {
      setNotice(error?.message || 'ذخیرهٔ متن انجام نشد.');
    } finally {
      setBusy(false);
    }
  };

  const saveBrand = async (event: FormEvent) => {
    event.preventDefault();
    setBusy(true);
    setNotice('');
    try {
      const endpoint = scope === 'platform' ? '/platform/customization/branding' : '/admin/customization/branding';
      await api(endpoint, { method: 'PUT', body: JSON.stringify(brand) });
      await refreshCustomization();
      setNotice('تنظیمات برند ذخیره شد.');
    } catch (error: any) {
      setNotice(error?.message || 'ذخیرهٔ برند انجام نشد.');
    } finally {
      setBusy(false);
    }
  };

  return <div data-customization-tools style={{ position: 'fixed', left: 14, bottom: 14, zIndex: 120, fontFamily: 'inherit', direction: 'rtl' }}>
    {!open && <button type="button" className="btn btn-primary" onClick={() => { setScope(isPlatform ? 'platform' : 'tenant'); setTab('brand'); setOpen(true); }}>سفارشی‌سازی</button>}
    {open && <section style={{ width: 'min(420px, calc(100vw - 28px))', maxHeight: 'min(82vh, 720px)', overflow: 'auto', background: '#fff', border: '1px solid #dfe4ee', borderRadius: 16, boxShadow: '0 18px 55px #10182838', padding: 16, color: '#172033' }}>
      <header style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8, marginBottom: 12 }}>
        <strong>وایت‌لیبل و متن‌های سامانه</strong>
        <button type="button" className="btn btn-quiet" onClick={() => { setOpen(false); setEditingText(false); }}>بستن</button>
      </header>
      {isPlatform && <label className="field" style={{ marginBottom: 12 }}>دامنهٔ تنظیم
        <select className="input" value={scope} onChange={event => setScope(event.target.value as 'platform' | 'tenant')}>
          <option value="platform">برند و متن پیش‌فرض سامانه</option>
          <option value="tenant" disabled={!hasTenant}>سازمان فعال {hasTenant ? '' : '(ابتدا یک سازمان را انتخاب کنید)'}</option>
        </select>
      </label>}
      <div className="tabs"><button type="button" className={tab === 'brand' ? 'on' : ''} onClick={() => { setTab('brand'); setEditingText(false); }}>هویت بصری</button><button type="button" className={tab === 'texts' ? 'on' : ''} onClick={() => setTab('texts')}>متن‌ها</button></div>
      {tab === 'brand' ? <form className="form-stack" onSubmit={saveBrand}>
        <label className="field">نام محصول / مدرسه<input className="input" value={brand.app_name} maxLength={180} onChange={event => setBrand({ ...brand, app_name: event.target.value })}/></label>
        <label className="field">شعار کوتاه<input className="input" value={brand.tagline} maxLength={180} onChange={event => setBrand({ ...brand, tagline: event.target.value })}/></label>
        <div className="two-col">
          <label className="field">رنگ اصلی<input className="input" type="color" value={brand.primary_color} onChange={event => setBrand({ ...brand, primary_color: event.target.value })}/></label>
          <label className="field">رنگ مکمل<input className="input" type="color" value={brand.accent_color} onChange={event => setBrand({ ...brand, accent_color: event.target.value })}/></label>
        </div>
        <label className="field">نام فونت فعال<input className="input" value={brand.font_family} maxLength={80} onChange={event => setBrand({ ...brand, font_family: event.target.value })}/><small>از نام یک فونت بارگذاری‌شده/موجود استفاده کنید.</small></label>
        <label className="field">مسیر لوگو در همین سایت<input className="input" dir="ltr" value={brand.logo_url} placeholder="/branding/logo.svg" onChange={event => setBrand({ ...brand, logo_url: event.target.value })}/></label>
        <label className="field">مسیر favicon<input className="input" dir="ltr" value={brand.favicon_url} placeholder="/branding/favicon.ico" onChange={event => setBrand({ ...brand, favicon_url: event.target.value })}/></label>
        <label className="field">عنوان صفحهٔ ورود<input className="input" value={brand.login_title} maxLength={180} onChange={event => setBrand({ ...brand, login_title: event.target.value })}/></label>
        <label className="field">پاورقی<input className="input" value={brand.footer_text} maxLength={500} onChange={event => setBrand({ ...brand, footer_text: event.target.value })}/></label>
        <button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'در حال ذخیره…' : 'ذخیرهٔ برند'}</button>
      </form> : <div className="form-stack">
        <p className="form-note">برای ویرایش یک نوشته، «انتخاب متن از صفحه» را روشن و سپس روی همان نوشته کلیک کنید. یا متن مبدأ را مستقیم وارد کنید. خالی‌گذاشتن جایگزین، override را حذف می‌کند.</p>
        <button type="button" className={`btn ${editingText ? 'btn-danger' : 'btn-secondary'}`} onClick={() => { setEditingText(value => !value); setSource(''); setReplacement(''); }}>{editingText ? 'لغو انتخاب از صفحه' : 'انتخاب متن از صفحه'}</button>
        {editingText && <small>حالت انتخاب فعال است؛ روی متن موردنظر کلیک کنید تا ویرایشگر آن باز شود.</small>}
        <form className="form-stack" onSubmit={saveText}>
          <label className="field">متن فعلی / مبدأ<textarea className="input textarea" value={source} maxLength={2000} onChange={event => setSource(event.target.value)}/></label>
          <label className="field">متن دلخواه<textarea className="input textarea" value={replacement} maxLength={2000} onChange={event => setReplacement(event.target.value)}/></label>
          <button className="btn btn-primary" type="submit" disabled={busy || !source.trim()}>{busy ? 'در حال ذخیره…' : 'ذخیرهٔ متن'}</button>
        </form>
      </div>}
      {notice && <p role="status" className="form-note" style={{ marginTop: 10 }}>{notice}</p>}
    </section>}
  </div>;
}
