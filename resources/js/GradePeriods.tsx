import { type FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { schoolApi } from './api';

type Period = {
  id: string; academic_year: string; name: string; period_type: 'regular' | 'summer' | 'makeup' | 'custom';
  starts_on: string; ends_on: string; status: 'active' | 'archived'; regulation_profile?: string | null;
  regulation_version?: string | null; regulation_source?: string | null;
};
type Props = { canManage: boolean; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
type Draft = Omit<Period, 'id' | 'status'>;
const blank = (): Draft => ({
  academic_year: '', name: '', period_type: 'custom', starts_on: '', ends_on: '',
  regulation_profile: '', regulation_version: '', regulation_source: '',
});
const labels: Record<Period['period_type'], string> = { regular: 'عادی', summer: 'تابستان', makeup: 'جبرانی', custom: 'سفارشی' };
const errorText = (error: any) => {
  const messages = error?.details && typeof error.details === 'object' ? Object.values(error.details).flat() : [];
  return (messages.find((value: any) => typeof value === 'string') as string | undefined) || error?.message || 'عملیات انجام نشد.';
};

export default function GradePeriods({ canManage, flash }: Props) {
  const [periods, setPeriods] = useState<Period[]>([]);
  const [draft, setDraft] = useState<Draft>(blank());
  const [editingId, setEditingId] = useState('');
  const [showArchived, setShowArchived] = useState(false);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const flashRef = useRef(flash);
  useEffect(() => { flashRef.current = flash; }, [flash]);

  const load = useCallback(async () => {
    if (!canManage) return;
    setLoading(true);
    try {
      const response: any = await schoolApi.gradePeriods(showArchived ? 'all' : 'active');
      setPeriods(response?.data || []);
    } catch (error) { flashRef.current(errorText(error), 'error'); }
    finally { setLoading(false); }
  }, [canManage, showArchived]);

  useEffect(() => { void load(); }, [load]);

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setSaving(true);
    try {
      if (editingId) await schoolApi.updateGradePeriod(editingId, draft);
      else await schoolApi.createGradePeriod(draft);
      flash(editingId ? 'بازهٔ کارنامه به‌روزرسانی شد.' : 'بازهٔ کارنامه ثبت شد.');
      setDraft(blank()); setEditingId(''); await load();
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };

  const beginEdit = (period: Period) => {
    setEditingId(period.id);
    setDraft({
      academic_year: period.academic_year, name: period.name, period_type: period.period_type,
      starts_on: period.starts_on, ends_on: period.ends_on, regulation_profile: period.regulation_profile || '',
      regulation_version: period.regulation_version || '', regulation_source: period.regulation_source || '',
    });
    window.scrollTo({ top: 0, behavior: 'smooth' });
  };

  const archive = async (period: Period) => {
    if (!window.confirm(`بازهٔ «${period.name}» بایگانی شود؟`)) return;
    setSaving(true);
    try { await schoolApi.archiveGradePeriod(period.id); flash('بازه بایگانی شد.'); await load(); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };

  if (!canManage) return <section className="card"><div className="form-note">برای مدیریت بازه‌های کارنامه مجوز «grades.manage» لازم است.</div></section>;

  return <>
    <section className="card">
      <div className="card-head"><div><h2>{editingId ? 'ویرایش بازهٔ گزارش' : 'تعریف بازهٔ گزارش'}</h2><p>مدرسه می‌تواند بازه‌ها را با نام و تاریخ دلخواه تعریف کند. بازه‌های هم‌پوشان مجازند.</p></div></div>
      <form className="form-stack" onSubmit={submit}>
        <div className="form-grid">
          <label className="field"><span>سال تحصیلی</span><input className="input" required maxLength={20} placeholder="مثلاً ۱۴۰۵-۱۴۰۶" value={draft.academic_year} onChange={e => setDraft({ ...draft, academic_year: e.target.value })}/></label>
          <label className="field"><span>نام بازه</span><input className="input" required maxLength={100} placeholder="مثلاً ارزشیابی میان‌دوره" value={draft.name} onChange={e => setDraft({ ...draft, name: e.target.value })}/></label>
          <label className="field"><span>نوع بازه</span><select className="input" value={draft.period_type} onChange={e => setDraft({ ...draft, period_type: e.target.value as Draft['period_type'] })}>{Object.entries(labels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label>
          <label className="field"><span>تاریخ شروع</span><input className="input" type="date" required value={draft.starts_on} onChange={e => setDraft({ ...draft, starts_on: e.target.value })}/></label>
          <label className="field"><span>تاریخ پایان</span><input className="input" type="date" required min={draft.starts_on || undefined} value={draft.ends_on} onChange={e => setDraft({ ...draft, ends_on: e.target.value })}/></label>
          <label className="field"><span>شناسهٔ پروفایل مقررات (اختیاری)</span><input className="input" maxLength={120} placeholder="فعلاً فقط برچسب مرجع؛ محاسبهٔ رسمی فعال نیست" value={draft.regulation_profile || ''} onChange={e => setDraft({ ...draft, regulation_profile: e.target.value })}/></label>
          <label className="field"><span>نسخه / سال اجرای مقررات</span><input className="input" maxLength={80} placeholder="برای مثال: نسخهٔ تأییدشدهٔ مدرسه" value={draft.regulation_version || ''} onChange={e => setDraft({ ...draft, regulation_version: e.target.value })}/></label>
          <label className="field"><span>مرجع تأیید / نشانی منبع</span><input className="input" maxLength={4000} placeholder="بخشنامه، شمارهٔ مصوبه یا یادداشت بازبینی" value={draft.regulation_source || ''} onChange={e => setDraft({ ...draft, regulation_source: e.target.value })}/></label>
        </div>
        <div className="form-note">ثبت بازه فقط تقویم گزارش را تعریف می‌کند؛ هنوز نمره‌ها را محاسبه یا کارنامهٔ رسمی صادر نمی‌کند. برای جلوگیری از ادعای نادرست، مرجع رسمی باید جداگانه بازبینی و نسخه‌گذاری شود.</div>
        <div className="inline-actions"><button className="btn btn-primary" type="submit" disabled={saving}>{saving ? 'در حال ذخیره…' : editingId ? 'ذخیرهٔ تغییرات' : 'ثبت بازه'}</button>{editingId && <button className="btn btn-secondary" type="button" onClick={() => { setEditingId(''); setDraft(blank()); }}>انصراف</button>}</div>
      </form>
    </section>
    <section className="card">
      <div className="card-head"><div><h2>بازه‌های تعریف‌شده</h2><p>هر نام در یک سال تحصیلی یکتا است؛ می‌توان چند بازه با تاریخ هم‌پوشان داشت.</p></div><label className="check-line"><input type="checkbox" checked={showArchived} onChange={e => setShowArchived(e.target.checked)}/> نمایش بایگانی‌شده‌ها</label></div>
      {loading ? <div className="loading"><span className="spinner"/>در حال دریافت بازه‌ها…</div> : periods.length === 0 ? <div className="empty"><span>◌</span><p>بازه‌ای ثبت نشده است.</p></div> : <div className="table-wrap"><table><thead><tr><th>نام</th><th>سال تحصیلی</th><th>نوع</th><th>از</th><th>تا</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>{periods.map(period => <tr key={period.id}><td><b>{period.name}</b>{period.regulation_profile && <div className="meta">پروفایل: {period.regulation_profile} {period.regulation_version ? `· ${period.regulation_version}` : ''}</div>}</td><td>{period.academic_year}</td><td>{labels[period.period_type]}</td><td>{period.starts_on}</td><td>{period.ends_on}</td><td><span className={`status status-${period.status}`}>{period.status === 'active' ? 'فعال' : 'بایگانی'}</span></td><td><div className="inline-actions">{period.status === 'active' && <><button className="btn btn-secondary" type="button" onClick={() => beginEdit(period)}>ویرایش</button><button className="btn btn-danger" type="button" disabled={saving} onClick={() => void archive(period)}>بایگانی</button></>}</div></td></tr>)}</tbody></table></div>}
    </section>
  </>;
}
