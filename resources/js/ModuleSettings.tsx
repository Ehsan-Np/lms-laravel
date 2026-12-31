import { useEffect, useState } from 'react';
import { schoolApi } from './api';

type ModuleState = { label: string; enabled: boolean; global_enabled: boolean; override: boolean | null; mutable: boolean };
const message = (error: unknown) => error instanceof Error ? error.message : 'عملیات انجام نشد.';

export default function ModuleSettings({ onUpdated }: { onUpdated?: (status: Record<string, boolean>) => void }) {
  const [modules, setModules] = useState<Record<string, ModuleState>>({});
  const [draft, setDraft] = useState<Record<string, boolean>>({});
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const load = async () => {
    setLoading(true);
    setError('');
    try {
      const response = await schoolApi.modules();
      const catalog = response?.modules || {};
      setModules(catalog);
      setDraft(Object.fromEntries(Object.entries(catalog).map(([key, item]: [string, any]) => [key, Boolean(item.enabled)])));
    } catch (exception) {
      setError(message(exception));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => { void load(); }, []);

  const save = async () => {
    const changed = Object.fromEntries(Object.keys(draft).filter(key => modules[key] && draft[key] !== modules[key].enabled).map(key => [key, draft[key]]));
    if (!Object.keys(changed).length) return;
    setSaving(true);
    setError('');
    setNotice('');
    try {
      const response = await schoolApi.saveModules(changed);
      const catalog = response?.modules || {};
      setModules(catalog);
      const status = Object.fromEntries(Object.entries(catalog).map(([key, item]: [string, any]) => [key, Boolean(item.enabled)]));
      setDraft(status);
      onUpdated?.(status);
      setNotice('وضعیت ماژول‌ها ذخیره شد.');
    } catch (exception) {
      setError(message(exception));
    } finally {
      setSaving(false);
    }
  };

  return <section className="card" aria-labelledby="module-settings-title">
    <div className="card-head"><div><h2 id="module-settings-title">ماژول‌های سازمان</h2><p>غیرفعال‌سازی یک ماژول، دسترسی API آن را نیز مسدود می‌کند. تنظیم این صفحه داده‌ها را حذف نمی‌کند.</p></div></div>
    {loading ? <p>در حال دریافت فهرست ماژول‌ها…</p> : error && !Object.keys(modules).length ? <div role="alert" className="form-note">{error} <button type="button" onClick={() => void load()}>تلاش دوباره</button></div> : <>
      <div className="table-wrap"><table><thead><tr><th>ماژول</th><th>وضعیت سازمان</th><th>محدودیت</th></tr></thead><tbody>
        {Object.entries(modules).map(([key, item]) => <tr key={key}><td>{item.label}</td><td><label className="check-line"><input type="checkbox" checked={draft[key] ?? item.enabled} disabled={!item.mutable || saving} onChange={event => setDraft(current => ({ ...current, [key]: event.target.checked }))}/>{draft[key] ? 'فعال' : 'غیرفعال'}</label></td><td>{!item.global_enabled ? 'غیرفعال در سطح سامانه' : item.mutable ? 'قابل تنظیم سازمانی' : 'قفل‌شده'}</td></tr>)}
      </tbody></table></div>
      {error && <p role="alert" className="form-note">{error}</p>}{notice && <p role="status" className="form-note">{notice}</p>}
      <div className="card-actions"><button type="button" className="btn btn-primary" disabled={saving || Object.keys(draft).every(key => draft[key] === modules[key]?.enabled)} onClick={() => void save()}>{saving ? 'در حال ذخیره…' : 'ذخیره وضعیت ماژول‌ها'}</button></div>
    </>}
  </section>;
}
