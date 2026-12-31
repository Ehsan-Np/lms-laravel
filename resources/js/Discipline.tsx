import { type FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { downloadDisciplineXlsx, schoolApi } from './api';
import PrintableReport, { printCurrentReport } from './PrintableReport';

type Row = Record<string, any>;
type Props = { role: string; canManage: boolean; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
type DisciplineRole = 'teacher' | 'staff' | 'finance' | 'guardian' | 'student';
type Visibility = Record<DisciplineRole, 'none' | 'summary' | 'full'>;
type FieldKey = 'student_identity' | 'classroom' | 'summary' | 'details' | 'action_taken' | 'follow_up_on' | 'created_at';
type FieldVisibility = Record<DisciplineRole, Record<FieldKey, boolean>>;
type RoleCategories = Record<DisciplineRole, string[]>;
const roles: DisciplineRole[] = ['teacher', 'staff', 'finance', 'guardian', 'student'];
const fields: FieldKey[] = ['student_identity', 'classroom', 'summary', 'details', 'action_taken', 'follow_up_on', 'created_at'];
const fieldLabels: Record<FieldKey, string> = { student_identity: 'هویت دانش‌آموز', classroom: 'کلاس', summary: 'عنوان کوتاه', details: 'شرح کامل', action_taken: 'اقدام انجام‌شده', follow_up_on: 'تاریخ پیگیری', created_at: 'زمان ثبت' };
const blankVisibility: Visibility = { teacher: 'none', staff: 'none', finance: 'none', guardian: 'none', student: 'none' };
const blankFieldVisibility = Object.fromEntries(roles.map(role => [role, Object.fromEntries(fields.map(field => [field, true]))])) as FieldVisibility;
const blankRoleCategories: RoleCategories = { teacher: ['*'], staff: ['*'], finance: ['*'], guardian: ['*'], student: ['*'] };
const blankCase = { student_id: '', classroom_id: '', incident_date: new Date().toISOString().slice(0, 10), category: '', summary: '', details: '', action_taken: '', status: 'open', follow_up_on: '' };
const roleLabels: Record<keyof Visibility, string> = { teacher: 'معلم', staff: 'کارمند', finance: 'مسئول مالی', guardian: 'سرپرست', student: 'دانش‌آموز' };
const levelLabels: Record<string, string> = { none: 'هیچ‌چیز نبیند', summary: 'فقط تاریخ/دسته/وضعیت', full: 'مشاهدهٔ کامل پرونده' };
const errorText = (error: any) => {
  const messages = error?.details && typeof error.details === 'object' ? Object.values(error.details).flat() : [];
  return (messages.find((value: any) => typeof value === 'string') as string | undefined) || error?.message || 'عملیات انجام نشد.';
};

export default function Discipline({ role, canManage, flash }: Props) {
  const [visibility, setVisibility] = useState<Visibility>(blankVisibility);
  const [fieldVisibility, setFieldVisibility] = useState<FieldVisibility>(blankFieldVisibility);
  const [roleCategories, setRoleCategories] = useState<RoleCategories>(blankRoleCategories);
  const [availableCategories, setAvailableCategories] = useState<string[]>([]);
  const [records, setRecords] = useState<Row[]>([]);
  const [showArchived, setShowArchived] = useState(false);
  const [recordPage, setRecordPage] = useState(1);
  const [recordLastPage, setRecordLastPage] = useState(1);
  const [analytics, setAnalytics] = useState<Row | null>(null);
  const [analyticsFrom, setAnalyticsFrom] = useState(() => new Date(Date.now() - 30 * 86400000).toISOString().slice(0, 10));
  const [analyticsTo, setAnalyticsTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [analyticsClassroomId, setAnalyticsClassroomId] = useState('');
  const [analyticsLoading, setAnalyticsLoading] = useState(false);
  const [myAppeals, setMyAppeals] = useState<Row[]>([]);
  const [appealQueue, setAppealQueue] = useState<Row[]>([]);
  const [appealQueueStatus, setAppealQueueStatus] = useState('pending');
  const [classrooms, setClassrooms] = useState<Row[]>([]);
  const [studentQuery, setStudentQuery] = useState('');
  const [students, setStudents] = useState<Row[]>([]);
  const [selectedStudent, setSelectedStudent] = useState<Row | null>(null);
  const [draft, setDraft] = useState<any>(blankCase);
  const [saving, setSaving] = useState(false);
  const [loading, setLoading] = useState(false);
  const [printReport, setPrintReport] = useState<{title:string;columns:{key:string;label:string}[];rows:Row[]}|null>(null);
  const flashRef = useRef(flash);
  useEffect(() => { flashRef.current = flash; }, [flash]);

  const loadRecords = async (archived = showArchived, page = recordPage) => {
    setLoading(true);
    try {
      const [result, appeals]: any[] = await Promise.all([
        schoolApi.disciplineRecords(undefined, archived ? 'archived' : undefined, page),
        ['student', 'guardian'].includes(role) ? schoolApi.disciplineMyAppeals() : Promise.resolve({ data: [] }),
      ]);
      setRecords(result?.data || []);
      setRecordPage(Number(result?.current_page || page));
      setRecordLastPage(Number(result?.last_page || 1));
      setMyAppeals(appeals?.data || []);
    } catch (error) { setRecords([]); flashRef.current(errorText(error), 'error'); }
    finally { setLoading(false); }
  };

  const loadAnalytics = useCallback(async () => {
    if (!canManage) return;
    setAnalyticsLoading(true);
    try {
      const result: any = await schoolApi.disciplineAnalytics({ from: analyticsFrom, to: analyticsTo, classroom_id: analyticsClassroomId || undefined });
      setAnalytics(result);
    } catch (error) { flashRef.current(errorText(error), 'error'); }
    finally { setAnalyticsLoading(false); }
  }, [canManage, analyticsFrom, analyticsTo, analyticsClassroomId]);

  const loadAppealQueue = async (status = appealQueueStatus) => {
    if (!canManage) return;
    try { const result: any = await schoolApi.disciplineAppealQueue(status); setAppealQueue(result?.data || []); }
    catch (error) { flashRef.current(errorText(error), 'error'); }
  };

  useEffect(() => {
    void loadRecords();
    if (canManage) {
      schoolApi.disciplineVisibility().then((result: any) => { setVisibility({ ...blankVisibility, ...(result?.role_visibility || {}) }); setFieldVisibility({ ...blankFieldVisibility, ...(result?.field_visibility || {}) }); setRoleCategories({ ...blankRoleCategories, ...(result?.role_categories || {}) }); setAvailableCategories(result?.available_categories || []); }).catch(error => flashRef.current(errorText(error), 'error'));
      schoolApi.classroom(1).then((result: any) => setClassrooms(result?.data || [])).catch(error => flashRef.current(errorText(error), 'error'));
    }
  }, [canManage, role]);
  useEffect(() => { if (canManage) void loadAppealQueue(); }, [canManage, appealQueueStatus]);
  useEffect(() => { if (canManage) void loadAnalytics(); }, [canManage, loadAnalytics]);
  useEffect(() => {
    if (!canManage || studentQuery.trim().length < 2) { setStudents([]); return; }
    let live = true;
    const timer = window.setTimeout(() => schoolApi.disciplineStudentOptions(studentQuery.trim()).then((result: any) => { if (live) setStudents(result?.data || []); }).catch(error => { if (live) flashRef.current(errorText(error), 'error'); }), 250);
    return () => { live = false; window.clearTimeout(timer); };
  }, [canManage, studentQuery]);

  const saveVisibility = async (event: FormEvent) => {
    event.preventDefault(); setSaving(true);
    try { const result: any = await schoolApi.saveDisciplineVisibility({ role_visibility: visibility, field_visibility: fieldVisibility, role_categories: roleCategories }); setVisibility({ ...blankVisibility, ...(result?.role_visibility || {}) }); setFieldVisibility({ ...blankFieldVisibility, ...(result?.field_visibility || {}) }); setRoleCategories({ ...blankRoleCategories, ...(result?.role_categories || {}) }); flash('دیدپذیری نقش، فیلد و دسته‌بندی ذخیره شد.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };

  const createRecord = async (event: FormEvent) => {
    event.preventDefault(); if (!selectedStudent) { flash('ابتدا دانش‌آموز را از فهرست انتخاب کنید.', 'error'); return; }
    setSaving(true);
    try { await schoolApi.createDisciplineRecord({ ...draft, student_id: selectedStudent.id, classroom_id: draft.classroom_id || null, follow_up_on: draft.follow_up_on || null }); setDraft(blankCase); setSelectedStudent(null); setStudentQuery(''); await loadRecords(); flash('پروندهٔ انضباطی ثبت شد.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };

  const exportRecords = async () => {
    setSaving(true);
    try {
      const blob = await downloadDisciplineXlsx();
      const url = URL.createObjectURL(blob);
      const link = window.document.createElement('a');
      link.href = url; link.download = 'گزارش-پرونده‌های-انضباطی.xlsx'; link.click();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
      flash('فایل Excel راست‌چین پرونده‌ها دریافت شد.');
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };

  const printRecords = async () => {
    setSaving(true);
    try { const result:any=await schoolApi.disciplinePrintData(); setPrintReport({title:result.title||'گزارش پرونده‌های انضباطی',columns:result.columns||[],rows:result.rows||[]}); }
    catch(error){flash(errorText(error),'error')}
    finally {setSaving(false)}
  };
  useEffect(() => { if (!printReport) return; const timer=window.setTimeout(()=>{printCurrentReport()},180); return ()=>window.clearTimeout(timer); },[printReport]);

  const submitAppeal = async (record: Row) => {
    const reason = window.prompt('دلیل درخواست بازبینی را بنویسید (حداقل ۱۰ نویسه):');
    if (!reason?.trim() || reason.trim().length < 10) { if (reason !== null) flash('دلیل باید دست‌کم ۱۰ نویسه باشد.', 'error'); return; }
    setSaving(true);
    try { await schoolApi.submitDisciplineAppeal(record.id, reason.trim()); await loadRecords(); flash('درخواست بازبینی ثبت شد.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };

  const resolveAppeal = async (appeal: Row, decision: 'accepted' | 'rejected') => {
    const resolution = window.prompt(decision === 'accepted' ? 'دلیل پذیرش درخواست را ثبت کنید:' : 'دلیل رد درخواست را ثبت کنید:');
    if (!resolution?.trim() || resolution.trim().length < 5) { if (resolution !== null) flash('توضیح تصمیم باید دست‌کم ۵ نویسه باشد.', 'error'); return; }
    setSaving(true);
    try { await schoolApi.resolveDisciplineAppeal(appeal.id, decision, resolution.trim()); await loadAppealQueue(); flash('درخواست بازبینی تعیین تکلیف شد.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };

  const archiveRecord = async (record: Row) => {
    const archive_reason = window.prompt('علت بایگانی (حداقل ۸ نویسه):');
    if (!archive_reason?.trim() || archive_reason.trim().length < 8) { if (archive_reason !== null) flash('علت بایگانی باید دست‌کم ۸ نویسه باشد.','error'); return; }
    setSaving(true); try { await schoolApi.archiveDisciplineRecord(record.id,{archive_reason:archive_reason.trim()}); await loadRecords(); flash('پرونده بایگانی شد؛ حذف دائمی انجام نشد.'); } catch(error) { flash(errorText(error),'error'); } finally { setSaving(false); }
  };
  const eraseRecord = async (record: Row) => {
    if (!window.confirm('حذف دائمی و غیرقابل‌بازگشت پرونده؟ اعتراض‌های متصل نیز حذف می‌شوند. این عملیات فقط دستی و audit‌شده است.')) return;
    const reason = window.prompt('علت حذف (حداقل ۸ نویسه؛ جزئیات حساس را در متن علت ننویسید):');
    if (!reason?.trim() || reason.trim().length < 8) { if (reason !== null) flash('علت حذف باید دست‌کم ۸ نویسه باشد.', 'error'); return; }
    if (window.prompt('برای تأیید حذف، DELETE را دقیق وارد کنید:') !== 'DELETE') return;
    setSaving(true);
    try {
      const result: any = await schoolApi.eraseDisciplineSensitiveRecord(record.id, { reason: reason.trim(), confirmation: 'DELETE' });
      await loadRecords();
      flash(`پرونده حذف و ممیزی شد؛ تعداد اعتراض‌های حذف‌شده: ${result?.dependent_appeals_removed ?? 0}.`);
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };
  const restoreRecord = async (record: Row) => {
    const restore_reason = window.prompt('علت بازگردانی از بایگانی (حداقل ۸ نویسه):');
    if (!restore_reason?.trim() || restore_reason.trim().length < 8) { if (restore_reason !== null) flash('علت بازگردانی باید دست‌کم ۸ نویسه باشد.','error'); return; }
    setSaving(true); try { await schoolApi.restoreDisciplineRecord(record.id,{restore_reason:restore_reason.trim()}); await loadRecords(); flash('پرونده از بایگانی خارج شد.'); } catch(error) { flash(errorText(error),'error'); } finally { setSaving(false); }
  };

  const closeRecord = async (record: Row) => {
    const note = window.prompt('نتیجهٔ پیگیری را بنویسید:');
    if (!note?.trim()) return;
    setSaving(true);
    try { await schoolApi.updateDisciplineRecord(record.id, { status: 'closed', action_taken: note.trim() }); await loadRecords(); flash('پرونده بسته و نتیجهٔ پیگیری ثبت شد.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setSaving(false); }
  };

  return <>
    {canManage && <section className="card"><div className="card-head"><div><h2>تنظیم دیدپذیری پروندهٔ انضباطی</h2><p>پیش‌فرض deny است. مدیر سازمان/مدرسه و مدیر سامانه همیشه دسترسی کامل دارند؛ سایر نقش‌ها طبق این جدول محدود می‌شوند.</p></div></div>
      <form className="form-stack" onSubmit={saveVisibility}>
        <div className="table-wrap"><table><thead><tr><th>نقش</th><th>سطح دسترسی</th></tr></thead><tbody>{roles.map(role => <tr key={role}><td>{roleLabels[role]}</td><td><select className="input" value={visibility[role]} onChange={event => setVisibility({ ...visibility, [role]: event.target.value as Visibility[typeof role] })}>{Object.entries(levelLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></td></tr>)}</tbody></table></div>
        <h3>فیلدهای قابل مشاهده در سطح کامل</h3>
        <div className="table-wrap"><table><thead><tr><th>نقش</th>{fields.map(field => <th key={field}>{fieldLabels[field]}</th>)}</tr></thead><tbody>{roles.map(role => <tr key={role}><td>{roleLabels[role]}</td>{fields.map(field => <td key={field}><input type="checkbox" aria-label={`${roleLabels[role]}: ${fieldLabels[field]}`} checked={Boolean(fieldVisibility[role]?.[field])} onChange={event => setFieldVisibility({ ...fieldVisibility, [role]: { ...fieldVisibility[role], [field]: event.target.checked } })}/></td>)}</tr>)}</tbody></table></div>
        <h3>دسته‌های مجاز برای هر نقش</h3>
        <div className="table-wrap"><table><thead><tr><th>نقش</th><th>دسته‌های قابل مشاهده</th></tr></thead><tbody>{roles.map(role => <tr key={role}><td>{roleLabels[role]}</td><td><select className="input" multiple size={Math.min(5, Math.max(2, availableCategories.length + 1))} aria-label={`دسته‌های مجاز برای ${roleLabels[role]}`} value={roleCategories[role] || ['*']} onChange={event => { const selected = Array.from(event.target.selectedOptions, option => option.value); setRoleCategories({ ...roleCategories, [role]: selected.includes('*') ? ['*'] : selected }); }}><option value="*">همهٔ دسته‌ها (از جمله دسته‌های آینده)</option>{availableCategories.map(category => <option key={category} value={category}>{category}</option>)}</select></td></tr>)}</tbody></table></div>
        <div className="form-note">سطح خلاصه فقط تاریخ رخداد، دسته و وضعیت را برمی‌گرداند. در سطح کامل نیز هر گروه فیلد و دستهٔ رخداد با deny-by-default قابل محدودکردن است. معلم فقط پرونده‌های کلاس‌های تخصیص‌یافته را می‌بیند؛ دانش‌آموز و سرپرست فقط پرونده‌های خود/فرزند مرتبط را می‌بینند. فهرست سفید دسته‌ها باعث می‌شود دستهٔ جدید تا افزودن مدیرانه دیده نشود.</div>
        <button className="btn btn-primary" type="submit" disabled={saving}>{saving ? 'در حال ذخیره…' : 'ذخیرهٔ سیاست دیدپذیری'}</button>
      </form>
    </section>}
    {canManage && <section className="card"><div className="card-head"><div><h2>گزارش تحلیلی پرونده‌های انضباطی</h2><p>فقط دادهٔ تجمیعی نمایش داده می‌شود؛ نام دانش‌آموز یا شرح رخداد در گزارش تحلیلی نیست.</p></div></div>
      <div className="form-grid"><label className="field"><span>از تاریخ</span><input className="input" type="date" max={analyticsTo} value={analyticsFrom} onChange={event => setAnalyticsFrom(event.target.value)}/></label><label className="field"><span>تا تاریخ</span><input className="input" type="date" min={analyticsFrom} value={analyticsTo} onChange={event => setAnalyticsTo(event.target.value)}/></label><label className="field"><span>کلاس</span><select className="input" value={analyticsClassroomId} onChange={event => setAnalyticsClassroomId(event.target.value)}><option value="">همهٔ کلاس‌های مدرسه</option>{classrooms.map(classroom => <option key={classroom.id} value={classroom.id}>{classroom.academic_year} · {classroom.grade} · {classroom.section_name}</option>)}</select></label></div>
      <div className="inline-actions"><button className="btn btn-primary" type="button" disabled={analyticsLoading || !analyticsFrom || !analyticsTo || analyticsFrom > analyticsTo} onClick={() => void loadAnalytics()}>{analyticsLoading ? 'در حال تهیه…' : 'تهیهٔ گزارش تجمیعی'}</button></div>
      {analyticsLoading ? <div className="loading"><span className="spinner"/>در حال بارگذاری آمار…</div> : analytics ? <><div className="form-grid"><div className="form-note">کل رخدادها: <b>{new Intl.NumberFormat('fa-IR').format(analytics.summary?.record_count || 0)}</b></div><div className="form-note">دانش‌آموزان یکتا: <b>{new Intl.NumberFormat('fa-IR').format(analytics.summary?.student_count || 0)}</b></div><div className="form-note">باز / نیازمند پیگیری: <b>{new Intl.NumberFormat('fa-IR').format((analytics.summary?.open_count || 0) + (analytics.summary?.follow_up_count || 0))}</b></div><div className="form-note">پیگیری معوق: <b>{new Intl.NumberFormat('fa-IR').format(analytics.summary?.overdue_count || 0)}</b></div></div><div className="table-wrap"><table><thead><tr><th>دسته</th><th>رخداد</th><th>دانش‌آموز یکتا</th></tr></thead><tbody>{(analytics.by_category || []).map((item: Row) => <tr key={item.category}><td>{item.category}</td><td>{new Intl.NumberFormat('fa-IR').format(item.record_count || 0)}</td><td>{new Intl.NumberFormat('fa-IR').format(item.student_count || 0)}</td></tr>)}</tbody></table></div></> : <div className="empty"><p>برای مشاهده، بازه را انتخاب و گزارش را تهیه کنید.</p></div>}
    </section>}
    {canManage && <section className="card"><div className="card-head"><div><h2>درخواست‌های بازبینی انضباطی</h2><p>درخواست‌ها به‌صورت غیرقابل‌حذف ثبت می‌شوند و هر درخواست فقط یک‌بار تعیین تکلیف می‌شود.</p></div><div className="inline-actions"><label className="field"><span>وضعیت درخواست‌ها</span><select className="input" aria-label="وضعیت درخواست‌ها" value={appealQueueStatus} onChange={event => setAppealQueueStatus(event.target.value)}><option value="pending">در انتظار</option><option value="all">همه</option><option value="accepted">پذیرفته‌شده</option><option value="rejected">ردشده</option></select></label><button className="btn btn-secondary" type="button" onClick={() => void loadAppealQueue()}>به‌روزرسانی</button></div></div>
      {appealQueue.length ? <div className="table-wrap"><table><thead><tr><th>تاریخ ثبت</th><th>ثبت‌کننده</th><th>رخداد</th><th>دلیل درخواست</th><th>تصمیم</th></tr></thead><tbody>{appealQueue.map(appeal => <tr key={appeal.id}><td>{appeal.created_at}</td><td>{appeal.appellant?.name || '—'}</td><td>{appeal.record?.incident_date} · {appeal.record?.category}<div className="meta">{appeal.record?.student?.first_name} {appeal.record?.student?.last_name} · {appeal.record?.summary}</div></td><td>{appeal.reason}</td><td>{appeal.status === 'pending' ? <div className="list-item"><button className="btn btn-primary" type="button" disabled={saving} onClick={() => void resolveAppeal(appeal, 'accepted')}>پذیرش</button><button className="btn btn-secondary" type="button" disabled={saving} onClick={() => void resolveAppeal(appeal, 'rejected')}>رد</button></div> : <>{appeal.status === 'accepted' ? 'پذیرفته‌شده' : 'ردشده'}<div className="meta">{appeal.resolution}</div></>}</td></tr>)}</tbody></table></div> : <div className="empty"><p>درخواست بازبینی ثبت‌نشده‌ای وجود ندارد.</p></div>}
    </section>}
    {canManage && <section className="card"><div className="card-head"><div><h2>ثبت رخداد انضباطی</h2><p>پروندهٔ جدید فقط برای دانش‌آموز فعال همین مدرسه ثبت می‌شود.</p></div></div>
      <form className="form-stack" onSubmit={createRecord}>
        <label className="field"><span>جست‌وجوی دانش‌آموز</span><input className="input" value={selectedStudent ? `${selectedStudent.label} · ${selectedStudent.detail || ''}` : studentQuery} onChange={event => { setSelectedStudent(null); setStudentQuery(event.target.value); }} placeholder="حداقل دو نویسه از نام یا شماره"/></label>
        {!selectedStudent && students.length > 0 && <div className="list-item">{students.map((student: Row) => <button className="btn btn-secondary" type="button" key={student.id} onClick={() => { setSelectedStudent(student); setStudentQuery(''); setStudents([]); }}>{student.label} · {student.detail || student.grade}</button>)}</div>}
        {selectedStudent && <div className="form-note">انتخاب‌شده: {selectedStudent.label} · {selectedStudent.detail || selectedStudent.grade}<button className="btn btn-quiet" type="button" onClick={() => setSelectedStudent(null)}>تغییر</button></div>}
        <div className="form-grid"><label className="field"><span>تاریخ رخداد</span><input className="input" type="date" required value={draft.incident_date} onChange={event => setDraft({ ...draft, incident_date: event.target.value })}/></label><label className="field"><span>دسته‌بندی</span><input className="input" required maxLength={60} value={draft.category} onChange={event => setDraft({ ...draft, category: event.target.value })} placeholder="مثلاً رفتاری، آموزشی، ایمنی"/></label><label className="field"><span>عنوان کوتاه</span><input className="input" required maxLength={180} value={draft.summary} onChange={event => setDraft({ ...draft, summary: event.target.value })}/></label><label className="field"><span>کلاس مرتبط</span><select className="input" required value={draft.classroom_id} onChange={event => setDraft({ ...draft, classroom_id: event.target.value })}><option value="">انتخاب کلاس ثبت‌شده</option>{classrooms.map(classroom => <option key={classroom.id} value={classroom.id}>{classroom.academic_year} · {classroom.grade} · {classroom.field_of_study || 'عمومی'} · {classroom.section_name}</option>)}</select></label><label className="field"><span>وضعیت پیگیری</span><select className="input" value={draft.status} onChange={event => setDraft({ ...draft, status: event.target.value })}><option value="open">باز</option><option value="follow_up">نیازمند پیگیری</option><option value="closed">بسته</option></select></label><label className="field"><span>پیگیری تا (اختیاری)</span><input className="input" type="date" min={draft.incident_date} value={draft.follow_up_on} onChange={event => setDraft({ ...draft, follow_up_on: event.target.value })}/></label></div>
        <label className="field"><span>شرح کامل (محرمانه)</span><textarea className="input textarea" required maxLength={5000} value={draft.details} onChange={event => setDraft({ ...draft, details: event.target.value })}/></label><label className="field"><span>اقدام انجام‌شده (اختیاری)</span><textarea className="input textarea" maxLength={3000} value={draft.action_taken} onChange={event => setDraft({ ...draft, action_taken: event.target.value })}/></label>
        <button className="btn btn-primary" type="submit" disabled={saving || !selectedStudent}>{saving ? 'در حال ثبت…' : 'ثبت پرونده'}</button>
      </form>
    </section>}
    {['student', 'guardian'].includes(role) && <section className="card"><div className="card-head"><div><h2>پیگیری درخواست‌های بازبینی من</h2><p>درخواست‌ها محرمانه‌اند و فقط برای ثبت‌کننده و مدیران مجاز نمایش داده می‌شوند.</p></div></div>
      {myAppeals.length ? <div className="table-wrap"><table><thead><tr><th>تاریخ ثبت</th><th>رخداد</th><th>دلیل</th><th>وضعیت</th><th>پاسخ مدیر</th></tr></thead><tbody>{myAppeals.map(appeal => <tr key={appeal.id}><td>{appeal.created_at}</td><td>{appeal.record?.incident_date} · {appeal.record?.category}</td><td>{appeal.reason}</td><td>{appeal.status === 'pending' ? 'در انتظار بررسی' : appeal.status === 'accepted' ? 'پذیرفته‌شده' : 'ردشده'}</td><td>{appeal.resolution || '—'}</td></tr>)}</tbody></table></div> : <div className="empty"><p>درخواستی ثبت نشده است.</p></div>}
    </section>}
    <section className="card"><div className="card-head"><div><h2>پرونده‌های قابل‌مشاهده</h2><p>اطلاعات پاسخ بر اساس نقش و سیاست دیدپذیری سمت سرور پالایش شده است.</p></div><div className="inline-actions">{canManage && <button className="btn btn-secondary" type="button" disabled={saving} onClick={() => void exportRecords()}>دریافت Excel راست‌چین</button>}{canManage && <button className="btn btn-secondary" type="button" disabled={saving} onClick={() => void printRecords()}>چاپ / ذخیره PDF</button>}{canManage && <button className="btn btn-secondary" type="button" disabled={loading} onClick={() => { const next = !showArchived; setShowArchived(next); void loadRecords(next, 1); }}>{showArchived ? 'نمایش پرونده‌های فعال' : 'نمایش بایگانی'}</button>}<button className="btn btn-secondary" type="button" disabled={loading} onClick={() => void loadRecords()}>به‌روزرسانی</button></div></div>
      {loading ? <div className="loading"><span className="spinner"/>در حال بارگذاری…</div> : records.length ? <div className="table-wrap"><table><thead><tr><th>تاریخ</th><th>دانش‌آموز</th><th>کلاس</th><th>دسته</th><th>وضعیت</th><th>شرح / جزئیات</th><th>عملیات</th></tr></thead><tbody>{records.map(record => <tr key={record.id}><td>{record.incident_date}</td><td>{record.student?.name || '—'}</td><td>{record.classroom || '—'}</td><td>{record.category}</td><td>{record.archived_at ? 'بایگانی‌شده · '+(record.status === 'closed' ? 'بسته' : record.status === 'follow_up' ? 'پیگیری' : 'باز') : record.status === 'closed' ? 'بسته' : record.status === 'follow_up' ? 'پیگیری' : 'باز'}</td><td>{record.visibility === 'full' ? <><div className="meta">شناسهٔ پرونده: {record.id}</div><b>{record.summary}</b><div className="meta">{record.details}</div>{record.action_taken && <div className="meta">اقدام: {record.action_taken}</div>}{record.archive && <div className="meta">بایگانی: {record.archive.archived_at} · {record.archive.archive_reason}</div>}</> : 'محدود بر اساس نقش'}</td><td>{canManage && showArchived && <button className="btn btn-secondary" type="button" disabled={saving} onClick={() => void restoreRecord(record)}>بازگردانی از بایگانی</button>}{canManage && !showArchived && <>{record.status !== 'closed' && <button className="btn btn-secondary" type="button" disabled={saving} onClick={() => void closeRecord(record)}>بستن پرونده</button>}<button className="btn btn-secondary" type="button" disabled={saving} onClick={() => void archiveRecord(record)}>بایگانی (بدون حذف)</button></>}{['organization_admin','school_manager','platform_admin'].includes(role)&&<button className="btn btn-danger" type="button" disabled={saving} onClick={() => void eraseRecord(record)}>حذف دستی پرونده</button>}{['student', 'guardian'].includes(role) && record.visibility !== 'none' && !myAppeals.some(appeal => appeal.record_id === record.id) && <button className="btn btn-secondary" type="button" disabled={saving} onClick={() => void submitAppeal(record)}>درخواست بازبینی</button>}</td></tr>)}</tbody></table></div> : <div className="empty"><span>◌</span><p>پرونده‌ای در دسترس نیست یا سطح دسترسی این نقش غیرفعال است.</p></div>}{recordLastPage > 1 && <div className="pagination"><span>صفحهٔ {recordPage} از {recordLastPage}</span><div><button className="btn btn-secondary" disabled={loading || recordPage <= 1} onClick={() => void loadRecords(showArchived, recordPage - 1)}>قبلی</button><button className="btn btn-secondary" disabled={loading || recordPage >= recordLastPage} onClick={() => void loadRecords(showArchived, recordPage + 1)}>بعدی</button></div></div>}
    </section>
    {printReport && <PrintableReport title={printReport.title} columns={printReport.columns} rows={printReport.rows} details={[`تعداد پرونده: ${new Intl.NumberFormat('fa-IR').format(printReport.rows.length)}`, 'فقط پرونده‌های فعال؛ بایگانی در این خروجی وارد نشده است']}/>}
  </>;
}
