import { useEffect, useMemo, useState } from 'react';
import { ApiError, schoolApi } from './api';

type Row = Record<string, any>;

const todayTehran = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Tehran', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
const fa = (value: any) => (value == null ? '—' : new Intl.NumberFormat('fa-IR').format(Number(value)));
const errorText = (e: unknown) => {
  const x = e as ApiError;
  const details = (x as any)?.details;
  if (details && typeof details === 'object' && !Array.isArray(details)) {
    const first = Object.values(details).flat().find((v) => typeof v === 'string');
    if (first) return String(first);
  }
  return (x as any)?.message || 'خطای نامشخص سامانه';
};
const operationLabels: Record<string, string> = {
  enroll: 'ثبت‌نام در کلاس',
  transfer: 'انتقال از کلاس دیگر',
  remove: 'خروج از کلاس',
  unchanged: 'بدون تغییر',
};
const statusLabels: Record<string, string> = { applied: 'اعمال‌شده', rolled_back: 'برگشت‌داده‌شده', applying: 'در حال اعمال' };

type Student = { id: string; name: string; detail?: string };

export default function RosterWorkflow({
  classroom,
  onChanged,
  flash,
}: {
  classroom: Row;
  onChanged: () => void;
  flash: (s: string, k?: 'success' | 'error' | 'info') => void;
}) {
  const initialStudents = useMemo<Student[]>(
    () => (classroom.students || []).map((s: Row) => ({ id: s.id, name: s.name, detail: s.student_number })),
    [classroom.id, classroom.students],
  );
  const [target, setTarget] = useState<Student[]>(initialStudents);
  const [effectiveOn, setEffectiveOn] = useState(todayTehran());
  const [query, setQuery] = useState('');
  const [options, setOptions] = useState<Student[]>([]);
  const [preview, setPreview] = useState<Row | null>(null);
  const [applyText, setApplyText] = useState('');
  const [batches, setBatches] = useState<Row[]>([]);
  const [rollbackFor, setRollbackFor] = useState<string | null>(null);
  const [rollbackDate, setRollbackDate] = useState(todayTehran());
  const [rollbackText, setRollbackText] = useState('');
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    setTarget(initialStudents);
    setPreview(null);
    setApplyText('');
  }, [initialStudents]);

  const loadBatches = async () => {
    try {
      const page = await schoolApi.rosterChangeBatches({ classroom_id: classroom.id });
      setBatches(Array.isArray(page?.data) ? page.data : []);
    } catch (e) {
      flash(errorText(e), 'error');
    }
  };
  useEffect(() => {
    void loadBatches();
    setRollbackFor(null);
  }, [classroom.id]);

  useEffect(() => {
    let live = true;
    const timer = window.setTimeout(async () => {
      try {
        const page = await schoolApi.classroomOptions('students', query);
        const list = Array.isArray(page?.data) ? page.data : [];
        if (live) setOptions(list.map((s: Row) => ({ id: s.id, name: s.label, detail: s.detail })));
      } catch (e) {
        if (live) flash(errorText(e), 'error');
      }
    }, 250);
    return () => {
      live = false;
      window.clearTimeout(timer);
    };
  }, [query]);

  const changeTarget = (next: Student[]) => {
    setTarget(next);
    setPreview(null);
    setApplyText('');
  };
  const toggle = (student: Student) => {
    changeTarget(target.some((s) => s.id === student.id) ? target.filter((s) => s.id !== student.id) : [...target, student]);
  };

  const runPreview = async () => {
    setBusy(true);
    try {
      const result = await schoolApi.previewRosterChange(classroom.id, {
        student_ids: target.map((s) => s.id),
        effective_on: effectiveOn,
      });
      setPreview(result);
      setApplyText('');
    } catch (e) {
      flash(errorText(e), 'error');
    } finally {
      setBusy(false);
    }
  };

  const changes: Row[] = preview?.changes || [];
  const actionable = changes.filter((c) => c.operation !== 'unchanged');

  const apply = async () => {
    if (!preview || applyText !== 'APPLY ROSTER') return;
    setBusy(true);
    try {
      await schoolApi.applyRosterChange(classroom.id, { student_ids: target.map((s) => s.id), effective_on: effectiveOn });
      flash('تغییر فهرست اعمال شد و در تاریخچه ثبت شد.');
      setPreview(null);
      setApplyText('');
      await loadBatches();
      onChanged();
    } catch (e) {
      flash(errorText(e), 'error');
      setPreview(null);
    } finally {
      setBusy(false);
    }
  };

  const rollback = async (batch: Row) => {
    if (rollbackText !== 'ROLLBACK ROSTER') return;
    setBusy(true);
    try {
      await schoolApi.rollbackRosterChange(batch.id, rollbackDate);
      flash('تغییر فهرست برگشت داده شد.');
      setRollbackFor(null);
      setRollbackText('');
      await loadBatches();
      onChanged();
    } catch (e) {
      flash(errorText(e), 'error');
    } finally {
      setBusy(false);
    }
  };

  const candidates = options.filter((o) => !target.some((t) => t.id === o.id));

  return (
    <section className="card roster-workflow" aria-labelledby="roster-workflow-title">
      <div className="card-head">
        <div>
          <h2 id="roster-workflow-title">تغییر فهرست کلاس «{classroom.grade} ـ {classroom.section_name}»</h2>
          <p>ابتدا فهرست نهایی و تاریخ اثر را مشخص کنید، سپس پیش‌نمایش را ببینید. تا تأیید صریح، هیچ عضویتی تغییر نمی‌کند.</p>
        </div>
      </div>

      <div className="form-grid">
        <label className="field">
          <span>تاریخ اثر تغییر</span>
          <input className="input" type="date" value={effectiveOn} onChange={(e) => { setEffectiveOn(e.target.value); setPreview(null); setApplyText(''); }} />
        </label>
        <label className="field">
          <span>جست‌وجوی دانش‌آموز فعال</span>
          <input className="input" value={query} onChange={(e) => setQuery(e.target.value)} placeholder="نام یا شناسه دانش‌آموزی" />
        </label>
      </div>

      <div className="form-grid">
        <section className="subcard">
          <h3>فهرست نهایی کلاس · {fa(target.length)} نفر</h3>
          <div className="item-list compact">
            {target.length === 0 && <p className="muted">دانش‌آموزی انتخاب نشده است. با این کار، همهٔ اعضای فعلی کلاس خارج می‌شوند.</p>}
            {target.map((s) => (
              <label className="check-line" key={s.id}>
                <input type="checkbox" checked onChange={() => toggle(s)} />
                <span>{s.name}{s.detail ? ` · ${s.detail}` : ''}</span>
              </label>
            ))}
          </div>
        </section>
        <section className="subcard">
          <h3>افزودن به فهرست</h3>
          <div className="item-list compact">
            {candidates.length === 0 && <p className="muted">موردی برای افزودن نیست یا جست‌وجو نتیجه‌ای نداشته است.</p>}
            {candidates.map((s) => (
              <label className="check-line" key={s.id}>
                <input type="checkbox" checked={false} onChange={() => toggle(s)} />
                <span>{s.name}{s.detail ? ` · ${s.detail}` : ''}</span>
              </label>
            ))}
          </div>
        </section>
      </div>

      <div className="inline-actions">
        <button type="button" className="btn btn-primary" disabled={busy || !effectiveOn} onClick={() => void runPreview()}>
          {busy ? 'در حال بررسی…' : 'پیش‌نمایش تغییرات'}
        </button>
      </div>

      {preview && (
        <section className="subcard" aria-live="polite">
          <h3>پیش‌نمایش · اثر از {preview.effective_on}</h3>
          <p>
            ثبت‌نام: {fa(preview.counts?.enroll || 0)} · انتقال: {fa(preview.counts?.transfer || 0)} · خروج: {fa(preview.counts?.remove || 0)} · بدون تغییر: {fa(preview.counts?.unchanged || 0)}
          </p>
          {changes.length > 0 && (
            <div className="table-wrap">
              <table>
                <thead>
                  <tr><th>دانش‌آموز</th><th>عملیات</th><th>پایهٔ قبلی</th><th>پایهٔ جدید</th></tr>
                </thead>
                <tbody>
                  {changes.map((c) => (
                    <tr key={`${c.student_id}-${c.operation}`}>
                      <td>{c.student_name}{c.student_number ? ` · ${c.student_number}` : ''}</td>
                      <td>{operationLabels[c.operation] || c.operation}</td>
                      <td>{c.from_grade || '—'}</td>
                      <td>{c.to_grade || '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          {actionable.length === 0 ? (
            <p className="muted">تغییری برای اعمال وجود ندارد.</p>
          ) : (
            <div className="form-grid">
              <label className="field">
                <span>برای اعمال، عبارت APPLY ROSTER را دقیقاً تایپ کنید</span>
                <input className="input" value={applyText} onChange={(e) => setApplyText(e.target.value)} autoComplete="off" />
              </label>
              <div className="inline-actions">
                <button type="button" className="btn btn-danger" disabled={busy || applyText !== 'APPLY ROSTER'} onClick={() => void apply()}>
                  اعمال تغییرات {fa(actionable.length)} مورد
                </button>
              </div>
            </div>
          )}
        </section>
      )}

      <section className="subcard">
        <h3>تاریخچهٔ تغییرات فهرست</h3>
        {batches.length === 0 ? (
          <p className="muted">هنوز تغییری برای این کلاس ثبت نشده است.</p>
        ) : (
          <div className="table-wrap">
            <table>
              <thead>
                <tr><th>تاریخ اثر</th><th>وضعیت</th><th>تعداد تغییر</th><th>برگشت</th></tr>
              </thead>
              <tbody>
                {batches.map((b) => (
                  <tr key={b.id}>
                    <td>{b.effective_on}</td>
                    <td>{statusLabels[b.status] || b.status}</td>
                    <td>{fa(b.change_count)}</td>
                    <td>
                      {b.status === 'applied' ? (
                        rollbackFor === b.id ? (
                          <div className="form-stack">
                            <input className="input" type="date" value={rollbackDate} onChange={(e) => setRollbackDate(e.target.value)} aria-label="تاریخ اثر برگشت" />
                            <input className="input" value={rollbackText} onChange={(e) => setRollbackText(e.target.value)} placeholder="ROLLBACK ROSTER" aria-label="تأیید برگشت" autoComplete="off" />
                            <div className="inline-actions">
                              <button type="button" className="btn btn-danger" disabled={busy || rollbackText !== 'ROLLBACK ROSTER'} onClick={() => void rollback(b)}>تأیید برگشت</button>
                              <button type="button" className="btn btn-secondary" onClick={() => { setRollbackFor(null); setRollbackText(''); }}>انصراف</button>
                            </div>
                          </div>
                        ) : (
                          <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => { setRollbackFor(b.id); setRollbackDate(todayTehran()); setRollbackText(''); }}>برگرداندن</button>
                        )
                      ) : (
                        <span className="muted">—</span>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </section>
  );
}
