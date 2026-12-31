import { type FormEvent, useEffect, useState } from 'react';
import { api } from './api';
import { applyFontTheme } from './fontTheme';

type FontChoice = { family_key: string; label: string; english_name?: string; license?: string; variable?: boolean; weights?: number[] };
type CustomFamily = { family_key: string; label: string; faces: { id: string; weight_from: number; weight_to: number; style: string; size: number; sha256: string }[] };
type FontCatalog = { selected_family_key: string; builtins: FontChoice[]; custom_families: CustomFamily[] };
const fa = (value: number) => new Intl.NumberFormat('fa-IR').format(value);

export default function PlatformFontSettings() {
  const [catalog, setCatalog] = useState<FontCatalog | null>(null);
  const [selected, setSelected] = useState('aradvf');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = async () => {
    try {
      const result = await api<FontCatalog>('/platform/appearance/fonts');
      setCatalog(result); setSelected(result.selected_family_key || 'aradvf');
    } catch (e: any) { setError(e?.message || 'فهرست فونت‌ها دریافت نشد.'); }
  };
  useEffect(() => { void load(); }, []);

  const saveDefault = async () => {
    setBusy(true); setError(''); setNotice('');
    try {
      await api('/platform/appearance/fonts/default', { method: 'PUT', body: JSON.stringify({ family_key: selected }) });
      await applyFontTheme(); setNotice('فونت پیش‌فرض کل سامانه ذخیره و برای همین صفحه هم اعمال شد.');
    } catch (e: any) { setError(e?.message || 'ذخیرهٔ فونت پیش‌فرض انجام نشد.'); }
    finally { setBusy(false); }
  };

  const upload = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault(); const form = event.currentTarget; const values = new FormData(form);
    setBusy(true); setError(''); setNotice('');
    try {
      await api('/platform/appearance/fonts/custom', { method: 'POST', body: values });
      form.reset(); await load(); await applyFontTheme(); setNotice('وزن فونت سفارشی به‌صورت محلی در پروژه ثبت شد. برای فعال‌کردن آن، از فهرست فونت پیش‌فرض انتخابش کنید.');
    } catch (e: any) { setError(e?.message || 'بارگذاری فونت انجام نشد.'); }
    finally { setBusy(false); }
  };

  const removeFamily = async (family: CustomFamily) => {
    if (!window.confirm(`همهٔ فایل‌های فونت «${family.label}» حذف شوند؟`)) return;
    setBusy(true); setError(''); setNotice('');
    try {
      await api(`/platform/appearance/fonts/custom/${encodeURIComponent(family.family_key)}`, { method: 'DELETE' });
      await load(); await applyFontTheme(); setNotice('فونت سفارشی حذف شد.');
    } catch (e: any) { setError(e?.message || 'حذف فونت انجام نشد.'); }
    finally { setBusy(false); }
  };

  const custom = catalog?.custom_families || [];
  return <section className="card platform-font-settings" dir="rtl">
    <div className="card-head"><div><h2>فونت سراسری سامانه</h2><p>فقط مدیر سامانه می‌تواند فونت همهٔ پنل‌ها و صفحات کاربران را تنظیم کند. فونت‌ها از فایل‌های محلی سرو می‌شوند و به CDN وابسته نیستند.</p></div></div>
    {error && <div className="toast error" role="alert">{error}</div>}{notice && <div className="toast success" role="status">{notice}</div>}
    <div className="form-grid">
      <label className="field"><span>فونت پیش‌فرض برای کل سامانه</span><select className="input" value={selected} onChange={e => setSelected(e.target.value)} disabled={!catalog || busy}>
        {(catalog?.builtins || []).map(font => <option key={font.family_key} value={font.family_key}>{font.label} · {font.license}{font.variable ? ' · متغیر' : ''}</option>)}
        {custom.map(font => <option key={font.family_key} value={font.family_key}>{font.label} · سفارشی</option>)}
      </select></label>
      <div className="field"><span>نمایش نمونه</span><div className="font-specimen">آموزش، دانایی و آیندهٔ روشن · ۱۲۳۴۵۶۷۸۹۰</div></div>
    </div>
    <div className="inline-actions"><button className="btn btn-primary" disabled={!catalog || busy} onClick={() => void saveDefault()}>{busy ? 'در حال ذخیره…' : 'ثبت فونت سراسری'}</button></div>
    <h3>افزودن فونت دلخواه</h3>
    <form className="form-stack" onSubmit={upload}>
      <div className="form-grid">
        <label className="field"><span>نام خانوادهٔ فونت</span><input name="family_label" className="input" required minLength={1} maxLength={120} placeholder="مثلاً نام فونت فارسی"/></label>
        <label className="field"><span>فایل فونت (WOFF2 / WOFF / TTF / OTF، حداکثر ۸ مگابایت)</span><input name="font" type="file" className="input" required accept=".woff2,.woff,.ttf,.otf,font/woff2,font/woff,font/ttf,font/otf"/></label>
        <label className="field"><span>وزن از (۱۰۰ تا ۹۰۰)</span><input name="weight_from" className="input" type="number" min="100" max="900" defaultValue="400" required/></label>
        <label className="field"><span>وزن تا (برای متغیرها بازه؛ برای ثابت همان وزن)</span><input name="weight_to" className="input" type="number" min="100" max="900" defaultValue="400" required/></label>
        <label className="field"><span>نوع فایل</span><select name="is_variable" className="input" defaultValue="0"><option value="0">وزن ثابت</option><option value="1">فونت متغیر</option></select></label>
        <label className="field"><span>سبک</span><select name="font_style" className="input" defaultValue="normal"><option value="normal">معمولی</option><option value="italic">خمیده</option></select></label>
      </div>
      <p className="form-note">برای فونت ثابت، وزن آغاز و پایان باید یکسان باشد. برای هر وزن از فایل جداگانه بارگذاری کنید و نام خانواده را یکسان بگذارید؛ فونت متغیر را با بازهٔ واقعی وزن آن ثبت کنید. مجوز استفاده و حق توزیع فونت سفارشی بر عهدهٔ بارگذار است.</p>
      <button className="btn btn-secondary" disabled={busy}>{busy ? 'در حال ثبت…' : 'بارگذاری فایل فونت'}</button>
    </form>
    <div className="table-wrap"><table><thead><tr><th>خانوادهٔ سفارشی</th><th>وزن‌ها و سبک</th><th>اندازه</th><th>SHA-256</th><th>عملیات</th></tr></thead><tbody>
      {custom.flatMap(family => family.faces.map(face => <tr key={face.id}><td>{family.label}</td><td>{fa(face.weight_from)} تا {fa(face.weight_to)} · {face.style === 'italic' ? 'خمیده' : 'معمولی'}</td><td>{fa(Math.ceil(face.size / 1024))} کیلوبایت</td><td><code>{face.sha256}</code></td><td>{family.family_key !== catalog?.selected_family_key && <button className="btn btn-danger" disabled={busy} onClick={() => void removeFamily(family)}>حذف خانواده</button>}</td></tr>))}
      {!custom.length && <tr><td colSpan={5}>هنوز فونت سفارشی بارگذاری نشده است.</td></tr>}
    </tbody></table></div>
    <p className="form-note">قلم‌های همراه پروژه و مجوزهای اعلام‌شده در <code>docs/FONT_BUNDLE_LICENSES.md</code> ثبت شده‌اند. فایل‌های XLSX نام خانوادهٔ فونت را در style می‌گذارند؛ نمایش دقیق آن‌ها روی دستگاه دریافت‌کننده به نصب فونت در همان دستگاه وابسته است.</p>
  </section>;
}
