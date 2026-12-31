import { type FormEvent, useEffect, useState } from 'react';
import { schoolApi } from './api';

type Item = Record<string, any>;
type Props = { flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
const today = () => { const now = new Date(); return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
const classifications = [
  ['present', 'معادل حاضر'], ['absent', 'معادل غایب'], ['late', 'معادل تأخیر'],
  ['excused', 'معادل موجه'], ['neutral', 'خنثی؛ در شمارش حضور/غیبت وارد نمی‌شود'],
];

export default function AttendanceStatusSettings({ flash }: Props) {
  const [items, setItems] = useState<Item[]>([]);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [code, setCode] = useState('custom_');
  const [label, setLabel] = useState('');
  const [classification, setClassification] = useState('neutral');
  const [countsAsOpportunity, setCountsAsOpportunity] = useState('');
  const [effectiveFrom, setEffectiveFrom] = useState(today());
  const [effectiveUntil, setEffectiveUntil] = useState('');
  const [busy, setBusy] = useState(false);

  const load = async (nextPage=page) => {
    try { const result: any = await schoolApi.attendanceStatusDefinitions('all',nextPage); setItems(result?.data || []); setPage(Number(result?.current_page||nextPage)); setLastPage(Number(result?.last_page||1)); }
    catch (error: any) { flash(error?.message || 'بارگذاری وضعیت‌های سفارشی ناموفق بود.', 'error'); }
  };
  useEffect(() => { void load(); }, []);

  const create = async (event: FormEvent) => {
    event.preventDefault(); setBusy(true);
    try {
      const normalizedCode = code.trim().toLowerCase();
      await schoolApi.createAttendanceStatusDefinition({ code: normalizedCode, label: label.trim(), classification, counts_as_opportunity: countsAsOpportunity === '1', effective_from: effectiveFrom, effective_until: effectiveUntil || null });
      flash('وضعیت سفارشی نسخه‌دار ثبت شد.');
      setCode('custom_'); setLabel(''); setClassification('neutral'); setCountsAsOpportunity(''); setEffectiveFrom(today()); setEffectiveUntil('');
      await load(1);
    } catch (error: any) { flash(error?.message || 'ثبت وضعیت انجام نشد.', 'error'); }
    finally { setBusy(false); }
  };

  const retire = async (item: Item) => {
    if (!window.confirm(`وضعیت «${item.label}» بازنشسته شود؟ سوابق موجود با طبقه‌بندی تاریخی خود باقی می‌مانند.`)) return;
    setBusy(true);
    try { await schoolApi.retireAttendanceStatusDefinition(item.id); flash('وضعیت برای ثبت‌های تازه بازنشسته شد؛ تاریخچه حفظ است.'); await load(); }
    catch (error: any) { flash(error?.message || 'بازنشسته‌سازی ناموفق بود.', 'error'); }
    finally { setBusy(false); }
  };

  return <section className="card">
    <header className="card-head"><div><h2>تعریف وضعیت‌های سفارشی حضورغیاب</h2><p>هر کد/معنا نسخه‌دار و تغییرناپذیر است. برای تغییر برچسب یا طبقه‌بندی، کد تازه بسازید و کد پیشین را بازنشسته کنید؛ سوابق گذشته با تعریف اصلی خود محاسبه می‌شوند.</p></div></header>
    <form className="form-stack" onSubmit={create}>
      <div className="form-grid">
        <label className="field"><span>کد پایدار (باید با custom_ آغاز شود)</span><input className="input" required pattern="custom_[a-z][a-z0-9_]*" maxLength={40} value={code} onChange={event => setCode(event.target.value.toLowerCase())}/></label>
        <label className="field"><span>برچسب نمایشی</span><input className="input" required maxLength={80} value={label} onChange={event => setLabel(event.target.value)}/></label>
        <label className="field"><span>معنای محاسباتی انتخاب‌شده توسط مدرسه</span><select className="input" value={classification} onChange={event => setClassification(event.target.value)}>{classifications.map(([value, name]) => <option key={value} value={value}>{name}</option>)}</select></label>
        <label className="field"><span>در سیاست غیبت مکرر به‌عنوان فرصت/وضعیت محاسباتی شمرده شود؟</span><select className="input" required value={countsAsOpportunity} onChange={event => setCountsAsOpportunity(event.target.value)}><option value="">انتخاب مدرسه</option><option value="1">بله؛ در مخرج و شمارشِ طبقه‌بندی‌شده منظور شود</option><option value="0">خیر؛ از شمارش و مخرج کنار گذاشته شود</option></select></label>
        <label className="field"><span>شروع اعتبار</span><input className="input" type="date" required value={effectiveFrom} onChange={event => setEffectiveFrom(event.target.value)}/></label>
        <label className="field"><span>پایان اعتبار (اختیاری)</span><input className="input" type="date" min={effectiveFrom} value={effectiveUntil} onChange={event => setEffectiveUntil(event.target.value)}/></label>
      </div>
      <p className="form-note">طبقه‌بندی، شمارندهٔ متناظر حاضر/غایب/تأخیر/موجه را تعیین می‌کند؛ انتخاب جداگانهٔ «فرصت غیبت مکرر» مشخص می‌کند آن طبقه‌بندی و مخرج فرصت‌ها هر دو محاسبه شوند یا وضعیت کاملاً از آن سیاست کنار گذاشته شود. طبقه‌بندی «خنثی» شمارندهٔ این چهار دسته را افزایش نمی‌دهد. هیچ‌یک از این انتخاب‌ها به‌تنهایی پیامد انضباطی یا نمره‌ای ایجاد نمی‌کند.</p>
      <button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'در حال ثبت…' : 'افزودن کد جدید'}</button>
    </form>
    <div className="table-wrap"><table><thead><tr><th>کد</th><th>برچسب</th><th>معادل محاسباتی</th><th>فرصت غیبت مکرر</th><th>اعتبار</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>{items.map(item => <tr key={item.id}><td>{item.code}</td><td>{item.label}</td><td>{classifications.find(([value]) => value === item.classification)?.[1] || item.classification}</td><td>{item.counts_as_opportunity ? 'بله' : 'خیر'}</td><td>{item.effective_from} تا {item.effective_until || 'بدون پایان'}</td><td>{item.status === 'active' ? 'فعال' : 'بازنشسته'}</td><td>{item.status === 'active' && <button className="btn btn-secondary" type="button" disabled={busy} onClick={() => void retire(item)}>بازنشسته‌سازی</button>}</td></tr>)}{items.length === 0 && <tr><td colSpan={7}>هنوز وضعیت سفارشی تعریف نشده است.</td></tr>}</tbody></table></div>{lastPage>1&&<div className="pagination"><span>صفحهٔ {page} از {lastPage}</span><div><button className="btn btn-secondary" disabled={busy||page<=1} onClick={()=>void load(page-1)}>قبلی</button><button className="btn btn-secondary" disabled={busy||page>=lastPage} onClick={()=>void load(page+1)}>بعدی</button></div></div>}
  </section>;
}
