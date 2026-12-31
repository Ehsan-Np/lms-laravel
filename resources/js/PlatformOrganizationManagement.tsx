import { FormEvent, useEffect, useState } from 'react';
import { api, schoolApi } from './api';
import PlatformFontSettings from './PlatformFontSettings';

export type PlatformOrganization = {
  id: string;
  name: string;
  slug: string;
  type: 'school' | 'training_center' | 'other';
  domain?: string | null;
  status: 'active' | 'suspended' | 'closed';
  memberships_count?: number;
  students_count?: number;
};

type Candidate = { id: string; name: string; email?: string | null };
const resultRows = (value: any): any[] => Array.isArray(value?.data) ? value.data : Array.isArray(value) ? value : [];
const apiError = (error: unknown) => error instanceof Error ? error.message : 'عملیات انجام نشد.';

export default function PlatformOrganizationManagement({
  organizations,
  onChoose,
  onLogout,
  meta,
  onReload,
  onChanged,
}: {
  organizations: PlatformOrganization[];
  meta: { current: number; last: number; total: number };
  onChoose: (id: string) => void;
  onLogout: () => void;
  onReload: (q?: string, status?: string, page?: number) => Promise<void>;
  onChanged: (q?: string, status?: string, page?: number) => Promise<void>;
}) {
  const [showCreate, setShowCreate] = useState(false);
  const [directorySearch, setDirectorySearch] = useState('');
  const [directoryStatus, setDirectoryStatus] = useState('');
  const [directoryPage, setDirectoryPage] = useState(1);
  const [editing, setEditing] = useState<PlatformOrganization | null>(null);
  const [name, setName] = useState('');
  const [slug, setSlug] = useState('');
  const [type, setType] = useState<PlatformOrganization['type']>('school');
  const [domain, setDomain] = useState('');
  const [status, setStatus] = useState<PlatformOrganization['status']>('active');
  const [candidateQuery, setCandidateQuery] = useState('');
  const [candidates, setCandidates] = useState<Candidate[]>([]);
  const [adminUserId, setAdminUserId] = useState('');
  const [loadingCandidates, setLoadingCandidates] = useState(false);
  const [loadingOrganizations, setLoadingOrganizations] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    let live = true;
    setLoadingOrganizations(true);
    const timer = window.setTimeout(() => { void onReload(directorySearch.trim(), directoryStatus, directoryPage).catch(exception => { if (live) setError(apiError(exception)); }).finally(() => { if (live) setLoadingOrganizations(false); }); }, directorySearch.trim() ? 250 : 0);
    return () => { live = false; window.clearTimeout(timer); };
  }, [directorySearch, directoryStatus, directoryPage]);

  useEffect(() => {
    if (!showCreate) return;
    let live = true;
    const timer = window.setTimeout(async () => {
      setLoadingCandidates(true);
      try {
        const response = await schoolApi.platformUsers(candidateQuery.trim());
        if (live) setCandidates(resultRows(response));
      } catch (exception) {
        if (live) setError(apiError(exception));
      } finally {
        if (live) setLoadingCandidates(false);
      }
    }, candidateQuery.trim() ? 250 : 0);
    return () => {
      live = false;
      window.clearTimeout(timer);
    };
  }, [showCreate, candidateQuery]);

  const beginCreate = () => {
    setError('');
    setName('');
    setSlug('');
    setType('school');
    setDomain('');
    setAdminUserId('');
    setCandidateQuery('');
    setShowCreate(true);
  };

  const beginEdit = (organization: PlatformOrganization) => {
    setError('');
    setEditing(organization);
    setName(organization.name);
    setDomain(organization.domain || '');
    setStatus(organization.status);
  };

  const createOrganization = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      await api('/platform/organizations', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          name: name.trim(),
          slug: slug.trim().toLowerCase(),
          type,
          domain: domain.trim() || null,
          admin_user_id: adminUserId,
        }),
      });
      setShowCreate(false);
      await onChanged(directorySearch.trim(), directoryStatus, directoryPage);
    } catch (exception) {
      setError(apiError(exception));
    } finally {
      setBusy(false);
    }
  };

  const updateOrganization = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!editing) return;
    setBusy(true);
    setError('');
    try {
      await api(`/platform/organizations/${editing.id}`, {
        method: 'PATCH',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ name: name.trim(), domain: domain.trim() || null, status }),
      });
      setEditing(null);
      await onChanged(directorySearch.trim(), directoryStatus, directoryPage);
    } catch (exception) {
      setError(apiError(exception));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="center-page" dir="rtl">
      <div className="context-card platform-org-card">
        <div className="auth-brand">
          <span className="brand-mark">م</span>
          <div><b>مدیریت سامانه</b><small>سازمان‌ها و دسترسی مدیران اولیه</small></div>
        </div>
        <div className="card-head">
          <div><h1>مدیریت سازمان‌ها</h1><p className="muted">سازمان فعال را برای ورود انتخاب کنید یا وضعیت tenantها را مدیریت کنید.</p></div>
          <div className="inline-actions">
            <button type="button" className="btn btn-secondary" onClick={() => { setError(''); setLoadingOrganizations(true); void onReload(directorySearch.trim(), directoryStatus, directoryPage).catch(exception => setError(apiError(exception))).finally(() => setLoadingOrganizations(false)); }}>بارگذاری مجدد</button>
            <button type="button" className="btn btn-primary" onClick={beginCreate}>＋ ایجاد سازمان</button>
          </div>
        </div>

        {error && <div className="toast error" role="alert">{error}</div>}

        {showCreate && <form className="mini-form platform-org-form" onSubmit={createOrganization}>
          <h2>ایجاد سازمان و تعیین مدیر اولیه</h2>
          <div className="two-col">
            <label className="field"><span>نام سازمان</span><input className="input" value={name} onChange={event => setName(event.target.value)} maxLength={200} required /></label>
            <label className="field"><span>شناسه کوتاه (slug)</span><input className="input" value={slug} onChange={event => setSlug(event.target.value.toLowerCase().replace(/[^a-z0-9-]/g, '-'))} minLength={3} maxLength={120} pattern="[a-z0-9][a-z0-9-]*[a-z0-9]" required /></label>
            <label className="field"><span>نوع سازمان</span><select className="input" value={type} onChange={event => setType(event.target.value as PlatformOrganization['type'])}><option value="school">مدرسه</option><option value="training_center">مرکز آموزشی</option><option value="other">سایر</option></select></label>
            <label className="field"><span>دامنه (اختیاری)</span><input className="input" type="text" value={domain} onChange={event => setDomain(event.target.value)} maxLength={255} placeholder="school.example.com" /></label>
          </div>
          <label className="field"><span>جست‌وجوی حساب فعال برای مدیر اولیه (نام یا ایمیل)</span><input className="input" value={candidateQuery} onChange={event => setCandidateQuery(event.target.value)} maxLength={120} placeholder="حداقل بخشی از نام یا ایمیل" /></label>
          <label className="field"><span>مدیر اولیه</span><select className="input" value={adminUserId} onChange={event => setAdminUserId(event.target.value)} required>
            <option value="">{loadingCandidates ? 'در حال جست‌وجو…' : 'یک حساب فعال انتخاب کنید'}</option>
            {candidates.map(candidate => <option key={candidate.id} value={candidate.id}>{candidate.name}{candidate.email ? ` · ${candidate.email}` : ''}</option>)}
          </select></label>
          <p className="form-note">فهرست فقط حساب‌های فعالِ غیر مدیرسامانه را نشان می‌دهد. شناسه‌ی ملی، شماره تلفن و اطلاعات ورود در این جست‌وجو دریافت نمی‌شوند.</p>
          <div className="inline-actions"><button className="btn btn-primary" type="submit" disabled={busy || !adminUserId}>{busy ? 'در حال ایجاد…' : 'ایجاد سازمان'}</button><button className="btn btn-secondary" type="button" onClick={() => { setShowCreate(false); setError(''); }}>انصراف</button></div>
        </form>}

        {editing && <form className="mini-form platform-org-form" onSubmit={updateOrganization}>
          <h2>ویرایش {editing.name}</h2>
          <div className="two-col">
            <label className="field"><span>نام سازمان</span><input className="input" value={name} onChange={event => setName(event.target.value)} maxLength={200} required /></label>
            <label className="field"><span>دامنه (اختیاری)</span><input className="input" value={domain} onChange={event => setDomain(event.target.value)} maxLength={255} /></label>
            <label className="field"><span>وضعیت دسترسی tenant</span><select className="input" value={status} onChange={event => setStatus(event.target.value as PlatformOrganization['status'])}><option value="active">فعال</option><option value="suspended">معلق</option><option value="closed">بسته</option></select></label>
          </div>
          <p className="form-note">تعلیق یا بستن سازمان دسترسی tenant آن را متوقف می‌کند؛ رکورد و داده‌ها حذف نمی‌شوند.</p>
          <div className="inline-actions"><button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'در حال ذخیره…' : 'ذخیره تغییرات'}</button><button className="btn btn-secondary" type="button" onClick={() => { setEditing(null); setError(''); }}>انصراف</button></div>
        </form>}

        <div className="two-col platform-org-filters">
          <label className="field"><span>جست‌وجوی نام، شناسه یا دامنه</span><input className="input" value={directorySearch} onChange={event => { setDirectorySearch(event.target.value); setDirectoryPage(1); }} maxLength={120} placeholder="جست‌وجو در سازمان‌ها" /></label>
          <label className="field"><span>فیلتر وضعیت</span><select className="input" value={directoryStatus} onChange={event => { setDirectoryStatus(event.target.value); setDirectoryPage(1); }}><option value="">همه وضعیت‌ها</option><option value="active">فعال</option><option value="suspended">معلق</option><option value="closed">بسته</option></select></label>
        </div>
        <p className="meta">{Number(meta.total).toLocaleString('fa-IR')} سازمان · صفحه {Number(meta.current).toLocaleString('fa-IR')} از {Number(meta.last).toLocaleString('fa-IR')}</p>
        {loadingOrganizations ? <div className="loading"><span className="spinner"/>در حال دریافت فهرست سازمان‌ها…</div> : organizations.length ? <div className="context-list">
          {organizations.map(organization => <article className="context-option platform-org-row" key={organization.id}>
            <span className="org-badge">⌂</span>
            <span className="platform-org-summary"><b>{organization.name}</b><small>{organization.slug} · {organization.domain || 'بدون دامنه'} · {organization.status === 'active' ? 'فعال' : organization.status === 'suspended' ? 'معلق' : 'بسته'}</small><small>{Number(organization.memberships_count || 0).toLocaleString('fa-IR')} عضویت · {Number(organization.students_count || 0).toLocaleString('fa-IR')} دانش‌آموز</small></span>
            <span className="inline-actions"><button type="button" className="btn btn-secondary" onClick={() => beginEdit(organization)}>مدیریت</button><button type="button" className="btn btn-primary" disabled={organization.status !== 'active'} onClick={() => onChoose(organization.id)}>{organization.status === 'active' ? 'ورود به سازمان' : 'غیرفعال'}</button></span>
          </article>)}
        </div> : <div className="empty"><span>◌</span><p>{meta.total ? 'سازمانی با این فیلتر پیدا نشد.' : 'هنوز سازمانی ساخته نشده است. برای شروع، سازمان نخست را ایجاد کنید.'}</p></div>}
        {meta.last > 1 && <div className="pagination"><span>صفحه {Number(meta.current).toLocaleString('fa-IR')} از {Number(meta.last).toLocaleString('fa-IR')}</span><div><button type="button" className="btn btn-secondary" disabled={directoryPage <= 1} onClick={() => setDirectoryPage(page => Math.max(1, page - 1))}>صفحه قبل</button><button type="button" className="btn btn-secondary" disabled={directoryPage >= meta.last} onClick={() => setDirectoryPage(page => Math.min(meta.last, page + 1))}>صفحه بعد</button></div></div>}

        <button type="button" className="btn btn-quiet" onClick={onLogout}>خروج از سامانه</button>
      </div>
      <PlatformFontSettings />
    </div>
  );
}
