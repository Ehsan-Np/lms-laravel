import { formatDateTime24 } from './time24';
import { type FormEvent, useEffect, useState } from 'react';
import { schoolApi } from './api';

type Policy = { family_documents_days: number | null; deleted_messages_days: number | null; approved_for_permanent_deletion: boolean; approved_at?: string | null };
const empty: Policy = { family_documents_days: null, deleted_messages_days: null, approved_for_permanent_deletion: false };
const errorText = (error: unknown) => error instanceof Error ? error.message : 'ذخیرهٔ سیاست نگهداری انجام نشد.';

export default function RetentionPolicy() {
  const [policy, setPolicy] = useState<Policy>(empty);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = async () => {
    setLoading(true); setError('');
    try {
      const result: any = await schoolApi.retentionPolicy();
      setPolicy({ ...empty, ...(result?.policy || {}) });
    } catch (e) { setError(errorText(e)); }
    finally { setLoading(false); }
  };

  useEffect(() => { void load(); }, []);

  const save = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault(); setSaving(true); setError(''); setNotice('');
    try {
      const result: any = await schoolApi.saveRetentionPolicy(policy);
      setPolicy({ ...empty, ...(result?.policy || policy) });
      setNotice('سیاست نگهداری مدرسه ذخیره و ممیزی شد.');
    } catch (e) { setError(errorText(e)); }
    finally { setSaving(false); }
  };

  const value = (key: 'family_documents_days' | 'deleted_messages_days') => policy[key] ?? '';
  const updateDays = (key: 'family_documents_days' | 'deleted_messages_days', raw: string) => setPolicy(current => ({ ...current, [key]: raw === '' ? null : Number(raw) }));

  return <section className="card" aria-labelledby="retention-policy-title">
    <div className="card-head"><div><h2 id="retention-policy-title">نگهداری و حذف داده‌های خصوصی</h2><p>مدت نگهداری مستقل این مدرسه برای فایل‌های خانوادگی و پیام‌های حذف‌شده. خالی یعنی نگهداری نامحدود/بدون حذف خودکار.</p></div></div>
    {loading ? <p>در حال دریافت سیاست نگهداری…</p> : <form className="form-stack" onSubmit={save}>
      <div className="form-grid">
        <label className="field"><span>فایل‌های خانوادگیِ حذف‌شده (روز)</span><input className="input" type="number" min="1" max="36500" value={value('family_documents_days')} onChange={e => updateDays('family_documents_days', e.target.value)} placeholder="بدون حذف خودکار"/><small>محاسبه از تاریخ حذف نرم؛ فایل‌های دارای توقف قانونی حفظ می‌شوند.</small></label>
        <label className="field"><span>پیام‌های حذف‌شده (روز)</span><input className="input" type="number" min="1" max="36500" value={value('deleted_messages_days')} onChange={e => updateDays('deleted_messages_days', e.target.value)} placeholder="بدون حذف خودکار"/><small>گزارش‌های نظارت/محتوا باعث استثنا از حذف می‌شوند.</small></label>
      </div>
      <label className="check-line"><input type="checkbox" checked={Boolean(policy.approved_for_permanent_deletion)} onChange={e => setPolicy(current => ({ ...current, approved_for_permanent_deletion: e.target.checked }))}/> این دوره‌ها بر اساس سیاست مصوب مدرسه برای حذف دائمی تأیید شده‌اند</label>
      <div className="form-note">تأیید این گزینه فقط سیاست را برای اجرای وظیفهٔ نگهداری آماده می‌کند؛ اجرای واقعی همچنان نیازمند dry-run، پشتیبان‌گیری و کلید تأیید عملیاتی سرور است. سوابق ممیزی و گزارش‌های نظارتی هرگز توسط این سیاست پاک نمی‌شوند. برای هر دسته مقدار ۱ تا ۳۶۵۰۰ روز (حد عملیاتی سامانه، نه قاعدهٔ قانونی) یا خالی (غیرفعال) انتخاب کنید.</div>
      {policy.approved_at && <p className="form-note">آخرین ثبت تأیید: {formatDateTime24(policy.approved_at)}</p>}
      {error && <p role="alert" className="form-note">{error}</p>}{notice && <p role="status" className="form-note">{notice}</p>}
      <div className="inline-actions"><button className="btn btn-primary" disabled={saving}>{saving ? 'در حال ذخیره…' : 'ذخیرهٔ سیاست نگهداری'}</button><button className="btn btn-secondary" type="button" disabled={saving} onClick={() => void load()}>بارگذاری مجدد</button></div>
    </form>}
  </section>;
}
