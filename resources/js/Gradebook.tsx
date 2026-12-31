import { formatDateTime24 } from './time24';
import { type FormEvent, useCallback, useEffect, useMemo, useState } from 'react';
import { downloadGradebookSnapshotXlsx, downloadGradePolicyDocument, schoolApi } from './api';
import PrintableReport, { printCurrentReport } from './PrintableReport';

type AnyRow = Record<string, any>;
type Props = { role: string; canManage: boolean; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
const unwrap = (value: any) => Array.isArray(value) ? value : Array.isArray(value?.data) ? value.data : [];
const message = (error: any) => {
  const messages = error?.details && typeof error.details === 'object' ? Object.values(error.details).flat() : [];
  return (messages.find((item: any) => typeof item === 'string') as string | undefined) || error?.message || 'عملیات انجام نشد.';
};
const stateName: Record<string, string> = { draft: 'پیش‌نویس', submitted: 'ارسال‌شده', published: 'منتشرشده' };
const markName: Record<string, string> = { scored: 'نمره', absent: 'غایب', excused: 'موجه', not_assessed: 'ارزیابی نشده' };

export default function Gradebook({ role, canManage, flash }: Props) {
  const [classrooms, setClassrooms] = useState<AnyRow[]>([]);
  const [periods, setPeriods] = useState<AnyRow[]>([]);
  const [profiles, setProfiles] = useState<AnyRow[]>([]);
  const [assessments, setAssessments] = useState<AnyRow[]>([]);
  const [selectedClass, setSelectedClass] = useState('');
  const [selectedPeriod, setSelectedPeriod] = useState('');
  const [selectedAssessment, setSelectedAssessment] = useState('');
  const [assessment, setAssessment] = useState<AnyRow | null>(null);
  const [students, setStudents] = useState<AnyRow[]>([]);
  const [revision, setRevision] = useState(1);
  const [saving, setSaving] = useState(false);
  const [sourceDocument, setSourceDocument] = useState<File | null>(null);
  const [subjectCode, setSubjectCode] = useState('');
  const [report, setReport] = useState<AnyRow | null>(null);
  const [snapshots, setSnapshots] = useState<AnyRow[]>([]);
  const [publishedVersion, setPublishedVersion] = useState<number | null>(null);
  const [policy, setPolicy] = useState({
    academic_year: '', policy_code: '', name: '', school_level: '', grade: '', academic_track: 'general', subject_type: 'standard',
    components: '[\n  {"code":"written","label":"کتبی","weight":1}\n]', score_scale: '20', precision_digits: '2', rounding_increment: '0.01', rounding_mode: 'half_up', passing_threshold: '', profile_origin: 'school_override', valid_from: '', valid_until: '', subject_catalog: '[]', verification_note: '', regulation_reference: '', regulation_version: '', regulation_source: '',
  });
  const [newAssessment, setNewAssessment] = useState({ policy_profile_id: '', subject_code: '', subject_name: '', component_code: '', title: '', maximum_score: '20' });
  const canEdit = canManage || role === 'teacher';
  const canReviewOfficial = ['organization_admin', 'school_manager', 'platform_admin'].includes(role);
  const reportPrintColumns = useMemo(() => {
    const first = report?.rows?.[0]; if (!first) return [];
    return [
      { key: 'student_name', label: 'نام دانش‌آموز' }, { key: 'student_number', label: 'شناسهٔ دانش‌آموزی' },
      ...Object.entries(first.components || {}).map(([code, component]: any) => ({ key: `component_${code}`, label: `${component.label || code} · ${component.weight ?? ''}` })),
      { key: 'calculated_score', label: 'نمرهٔ محاسبه‌شده' }, { key: 'pass_status', label: 'وضعیت قبولی' },
    ];
  }, [report]);
  const reportPrintRows = useMemo(() => (report?.rows || []).map((row: AnyRow) => {
    const output: AnyRow = { student_name: row.student_name, student_number: row.student_number };
    for (const [code, component] of Object.entries(row.components || {}) as [string, any][]) output[`component_${code}`] = component.score ?? 'نیازمند تکمیل';
    output.calculated_score = row.calculated_score ?? `ناقص: ${(row.missing_components || []).join('، ')}`;
    output.pass_status = row.pass_status === null || row.pass_status === undefined ? '—' : row.pass_status ? 'قبول' : 'نیازمند بررسی';
    return output;
  }), [report]);

  const flashError = (error: unknown) => flash(message(error), 'error');
  const loadSetup = useCallback(async () => {
    try {
      const [classResult, periodResult, profileResult] = await Promise.all([
        schoolApi.gradebookClassrooms(), schoolApi.gradePeriods('active'), schoolApi.gradePolicies(undefined, 'all'),
      ]);
      const classes = unwrap(classResult);
      setClassrooms(classes);
      setPeriods(unwrap(periodResult));
      setProfiles(unwrap(profileResult));
      if (!selectedClass && classes.length) setSelectedClass(classes[0].id);
    } catch (error) { flashError(error); }
  }, []);

  const loadAssessments = useCallback(async () => {
    if (!selectedClass) { setAssessments([]); return; }
    try {
      const result = await schoolApi.gradeAssessments({ classroom_id: selectedClass, ...(selectedPeriod ? { report_period_id: selectedPeriod } : {}) });
      setAssessments(unwrap(result));
    } catch (error) { flashError(error); }
  }, [selectedClass, selectedPeriod]);

  useEffect(() => { void loadSetup(); }, [loadSetup]);
  useEffect(() => { void loadAssessments(); }, [loadAssessments]);

  const loadEntries = async (id: string) => {
    setSelectedAssessment(id);
    setReport(null);
    if (!id) { setAssessment(null); setStudents([]); return; }
    try {
      const result: any = await schoolApi.gradeEntries(id);
      setAssessment(result.assessment);
      setRevision(result.assessment?.revision || 1);
      setStudents((result.students || []).map((student: AnyRow) => ({
        ...student,
        mark_status: student.entry?.mark_status || 'scored',
        score: student.entry?.score == null ? '' : String(student.entry.score),
        teacher_note: student.entry?.teacher_note || '',
      })));
    } catch (error) { flashError(error); }
  };

  const createPolicy = async (event: FormEvent) => {
    event.preventDefault(); setSaving(true);
    try {
      const components = JSON.parse(policy.components);
      const subject_catalog = JSON.parse(policy.subject_catalog || '[]');
      const payload = { ...policy, components, subject_catalog, valid_from: policy.valid_from || null, valid_until: policy.valid_until || null, score_scale: Number(policy.score_scale), precision_digits: Number(policy.precision_digits), rounding_increment: Number(policy.rounding_increment), passing_threshold: policy.passing_threshold === '' ? null : Number(policy.passing_threshold) };
      await schoolApi.createGradePolicy(payload, policy.profile_origin === 'official_candidate' ? sourceDocument || undefined : undefined);
      flash(policy.profile_origin === 'official_candidate' ? 'نسخهٔ نامزد رسمی ساخته شد؛ تا بازبینی مستقل قابل استفاده نیست.' : 'نسخهٔ محلی و غیررسمی پروفایل نمره‌دهی ایجاد شد.');
      setPolicy(current => ({ ...current, policy_code: '', name: '' }));
      setSourceDocument(null);
      await loadSetup();
    } catch (error) { flashError(error); }
    finally { setSaving(false); }
  };

  const downloadPolicyDocument = async (profile: AnyRow) => {
    try {
      const blob = await downloadGradePolicyDocument(profile.id);
      const url = URL.createObjectURL(blob);
      const link = window.document.createElement('a');
      link.href = url; link.download = profile.source_document_name || `${profile.policy_code}-official.pdf`; link.click();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (error) { flashError(error); }
  };

  const verifyPolicy = async (profile: AnyRow, decision: 'approved' | 'rejected') => {
    const prompt = decision === 'approved'
      ? 'پس از تطبیق متن رسمی/ابلاغی، hash سند، پایه/رشته/سال و فهرست کد درس با نسخهٔ مرجع، یادداشت بازبینی را ثبت کنید:'
      : 'دلیل رد یا شواهد ناقص را ثبت کنید:';
    const note = window.prompt(prompt);
    if (!note?.trim() || note.trim().length < 5) { if (note !== null) flash('یادداشت تصمیم باید دست‌کم ۵ نویسه باشد.', 'error'); return; }
    setSaving(true);
    try {
      await schoolApi.verifyGradePolicy(profile.id, { decision, note: note.trim() });
      flash(decision === 'approved' ? 'پروفایل پس از تأیید مستقل فعال شد.' : 'پروفایل رد شد و قابل استفاده نیست.', decision === 'approved' ? 'success' : 'info');
      await loadSetup();
    } catch (error) { flashError(error); }
    finally { setSaving(false); }
  };

  const createAssessment = async (event: FormEvent) => {
    event.preventDefault(); setSaving(true);
    try {
      await schoolApi.createGradeAssessment({ ...newAssessment, classroom_id: selectedClass, report_period_id: selectedPeriod, maximum_score: Number(newAssessment.maximum_score) });
      flash('ارزیابی در وضعیت پیش‌نویس ساخته شد.');
      setNewAssessment(current => ({ ...current, title: '' }));
      await loadAssessments();
    } catch (error) { flashError(error); }
    finally { setSaving(false); }
  };

  const saveEntries = async () => {
    if (!assessment) return;
    setSaving(true);
    try {
      const entries = students.map(student => ({ student_id: student.id, mark_status: student.mark_status, score: student.mark_status === 'scored' ? (student.score === '' ? null : Number(student.score)) : null, teacher_note: student.teacher_note || null }));
      const result: any = await schoolApi.saveGradeEntries(assessment.id, { expected_revision: revision, entries });
      setRevision(result.assessment.revision);
      flash('نمره‌ها ذخیره شدند.');
      await loadEntries(assessment.id);
      await loadAssessments();
    } catch (error) { flashError(error); }
    finally { setSaving(false); }
  };

  const submitAssessment = async () => {
    if (!assessment || !window.confirm('دفتر نمره برای بررسی و انتشار ارسال شود؟')) return;
    setSaving(true);
    try { await schoolApi.submitGradeAssessment(assessment.id); flash('دفتر نمره ارسال شد.'); await loadEntries(assessment.id); await loadAssessments(); }
    catch (error) { flashError(error); }
    finally { setSaving(false); }
  };

  const publishAssessment = async () => {
    if (!assessment || !window.confirm('نمره‌های این ارزیابی برای گزارش کارنامه منتشر شوند؟')) return;
    setSaving(true);
    try { await schoolApi.publishGradeAssessment(assessment.id); flash('ارزیابی منتشر شد.'); await loadEntries(assessment.id); await loadAssessments(); }
    catch (error) { flashError(error); }
    finally { setSaving(false); }
  };

  const reopenAssessment = async () => {
    if (!assessment) return;
    const reason = window.prompt('دلیل بازگشایی (حداقل ۵ نویسه):');
    if (!reason) return;
    setSaving(true);
    try { await schoolApi.reopenGradeAssessment(assessment.id, reason); flash('دفتر نمره بازگشایی شد.'); await loadEntries(assessment.id); await loadAssessments(); }
    catch (error) { flashError(error); }
    finally { setSaving(false); }
  };

  const reportFilters = () => ({ classroom_id: selectedClass, report_period_id: selectedPeriod, subject_code: subjectCode.trim() });
  const loadSnapshots = async () => {
    if (!selectedClass || !selectedPeriod || !subjectCode.trim()) { setSnapshots([]); return; }
    const result: any = await schoolApi.gradeReportSnapshots(reportFilters());
    setSnapshots(unwrap(result));
  };
  const calculateReport = async () => {
    if (!selectedClass || !selectedPeriod || !subjectCode.trim()) return;
    try { const result: any = await schoolApi.gradeReport(reportFilters()); setReport(result.report); setPublishedVersion(null); await loadSnapshots(); }
    catch (error) { flashError(error); }
  };
  const publishReport = async () => {
    if (!report || report.status !== 'calculated' || !window.confirm('نسخهٔ نهایی و تغییرناپذیر کارنامه برای این درس منتشر شود؟')) return;
    setSaving(true);
    try {
      const result: any = await schoolApi.publishGradeReport(reportFilters());
      setReport(result.snapshot.report_payload); setPublishedVersion(result.snapshot.version);
      flash(`نسخهٔ ${result.snapshot.version} ثبت و برای بازبینی مستقل ارسال شد.`); await loadSnapshots();
    } catch (error) { flashError(error); }
    finally { setSaving(false); }
  };
  const viewSnapshot = async (id: string) => {
    try { const result: any = await schoolApi.gradeReportSnapshot(id); const status = result.snapshot.review?.decision === 'approved' ? 'published' : 'pending_review'; setReport({ ...result.snapshot.report, status }); setPublishedVersion(result.snapshot.version); }
    catch (error) { flashError(error); }
  };
  const downloadSnapshotXlsx = async (snapshot: AnyRow) => {
    try {
      const blob = await downloadGradebookSnapshotXlsx(snapshot.id);
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `کارنامه-نسخه-${snapshot.version}.xlsx`;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (error) { flashError(error); }
  };
  const reviewSnapshot = async (snapshot: AnyRow, decision: 'approved' | 'rejected') => {
    const reason = decision === 'rejected' ? window.prompt('دلیل رد کارنامه (حداقل ۵ نویسه):') : window.prompt('یادداشت بازبینی (اختیاری):') || '';
    if (decision === 'rejected' && !reason) return;
    try {
      await schoolApi.reviewGradeReport(snapshot.id, decision, reason || undefined);
      flash(decision === 'approved' ? 'کارنامه پس از بازبینی مستقل منتشر شد.' : 'کارنامه رد شد؛ اصلاحات و نسخهٔ تازه لازم است.', decision === 'approved' ? 'success' : 'info');
      await loadSnapshots();
    } catch (error) { flashError(error); }
  };

  const selectedPolicyProfile = useMemo(() => profiles.find(item => item.id === newAssessment.policy_profile_id), [profiles, newAssessment.policy_profile_id]);
  const components = useMemo(() => Array.isArray(selectedPolicyProfile?.components) ? selectedPolicyProfile.components : [], [selectedPolicyProfile]);
  const officialSubjects = useMemo(() => Array.isArray(selectedPolicyProfile?.subject_catalog) ? selectedPolicyProfile.subject_catalog : [], [selectedPolicyProfile]);

  return <>
    {canManage && <section className="card">
      <div className="card-head"><div><h2>نسخهٔ پروفایل نمره‌دهی</h2><p>قواعد رسمی را فقط پس از تأیید مدرسه وارد کنید؛ ایجاد با همان کد، نسخهٔ تازه می‌سازد و نسخهٔ پیشین را بازنشسته می‌کند.</p></div></div>
      <form className="form-stack" onSubmit={createPolicy}>
        <div className="form-grid">
          <label className="field"><span>سال تحصیلی</span><input className="input" required value={policy.academic_year} onChange={e => setPolicy({ ...policy, academic_year: e.target.value })}/></label>
          <label className="field"><span>کد سیاست</span><input className="input" required value={policy.policy_code} onChange={e => setPolicy({ ...policy, policy_code: e.target.value })}/></label>
          <label className="field"><span>نام نسخه</span><input className="input" required value={policy.name} onChange={e => setPolicy({ ...policy, name: e.target.value })}/></label>
          <label className="field"><span>مقطع</span><input className="input" required value={policy.school_level} onChange={e => setPolicy({ ...policy, school_level: e.target.value })}/></label>
          <label className="field"><span>پایه (کد کلاس)</span><input className="input" required value={policy.grade} onChange={e => setPolicy({ ...policy, grade: e.target.value })}/></label>
          <label className="field"><span>رشته یا general</span><input className="input" required value={policy.academic_track} onChange={e => setPolicy({ ...policy, academic_track: e.target.value })}/></label>
          <label className="field"><span>نوع درس</span><input className="input" required value={policy.subject_type} onChange={e => setPolicy({ ...policy, subject_type: e.target.value })}/></label>
          <label className="field"><span>منشأ پروفایل</span><select className="input" value={policy.profile_origin} onChange={e => setPolicy({ ...policy, profile_origin: e.target.value })}><option value="school_override">سفارشی مدرسه (غیررسمی)</option><option value="official_candidate">نامزد رسمی؛ نیازمند تأیید مستقل</option></select></label>
          <label className="field"><span>شروع اعتبار (اختیاری برای محلی؛ الزامی برای رسمی)</span><input className="input" type="date" required={policy.profile_origin === 'official_candidate'} value={policy.valid_from} onChange={e => setPolicy({ ...policy, valid_from: e.target.value })}/></label>
          <label className="field"><span>پایان اعتبار</span><input className="input" type="date" min={policy.valid_from || undefined} value={policy.valid_until} onChange={e => setPolicy({ ...policy, valid_until: e.target.value })}/></label>
          <label className="field"><span>مقیاس نمره</span><input className="input" type="number" min="0.01" step="0.01" required value={policy.score_scale} onChange={e => setPolicy({ ...policy, score_scale: e.target.value })}/></label>
          <label className="field"><span>دقت اعشار</span><input className="input" type="number" min="0" max="4" required value={policy.precision_digits} onChange={e => setPolicy({ ...policy, precision_digits: e.target.value })}/></label>
          <label className="field"><span>گام گردکردن</span><input className="input" type="number" min="0.001" step="0.001" required value={policy.rounding_increment} onChange={e => setPolicy({ ...policy, rounding_increment: e.target.value })}/></label>
          <label className="field"><span>روش گردکردن</span><select className="input" value={policy.rounding_mode} onChange={e => setPolicy({ ...policy, rounding_mode: e.target.value })}><option value="half_up">نیم به بالا</option><option value="half_down">نیم به پایین</option><option value="up">به بالا</option><option value="down">به پایین</option></select></label>
          <label className="field"><span>حد نصاب قبولی</span><input className="input" type="number" min="0" step="0.01" value={policy.passing_threshold} onChange={e => setPolicy({ ...policy, passing_threshold: e.target.value })}/></label>
          <label className="field"><span>مرجع مقررات (اختیاری)</span><input className="input" value={policy.regulation_reference} onChange={e => setPolicy({ ...policy, regulation_reference: e.target.value })}/></label>
          <label className="field"><span>نسخه مقررات</span><input className="input" value={policy.regulation_version} onChange={e => setPolicy({ ...policy, regulation_version: e.target.value })}/></label>
          <label className="field"><span>منبع/نشانی/شمارهٔ ابلاغ</span><input className="input" required={policy.profile_origin === 'official_candidate'} value={policy.regulation_source} onChange={e => setPolicy({ ...policy, regulation_source: e.target.value })}/></label>
          {policy.profile_origin === 'official_candidate' && <><label className="field"><span>بارگذاری PDF رسمی (حداکثر ۲۰ مگابایت؛ hash سمت سرور محاسبه می‌شود)</span><input key={sourceDocument?.name || 'empty-source-document'} className="input" type="file" accept="application/pdf,.pdf" required onChange={e => setSourceDocument(e.target.files?.[0] || null)}/></label><label className="field"><span>فهرست رسمی کد و عنوان درس (JSON مستند)</span><textarea className="input textarea" rows={5} required value={policy.subject_catalog} onChange={e => setPolicy({ ...policy, subject_catalog: e.target.value })}/></label></>}
          <label className="field"><span>یادداشت تهیه‌کننده</span><input className="input" value={policy.verification_note} onChange={e => setPolicy({ ...policy, verification_note: e.target.value })}/></label>
          <label className="field"><span>مؤلفه‌ها به صورت JSON (وزن نسبی)</span><textarea className="input textarea" rows={4} required value={policy.components} onChange={e => setPolicy({ ...policy, components: e.target.value })}/></label>
        </div>
        <p className="form-note">نمونه: [{'{'}"code":"written","label":"کتبی","weight":2{' }'}]. وزن‌ها نسبی‌اند و در محاسبه نرمال می‌شوند. این سامانه هیچ قاعدهٔ رسمی را از پیش فرض نمی‌کند.</p>
        <button className="btn btn-primary" disabled={saving}>ایجاد نسخهٔ پروفایل</button>
      </form>
      {profiles.some(item => item.profile_origin === 'official_candidate' && item.verification_status === 'pending') && <div className="form-stack"><h3>نامزدهای منتظر تأیید مستقل</h3><div className="table-wrap"><table><thead><tr><th>پروفایل</th><th>سال/پایه/رشته</th><th>شواهد</th><th>تصمیم</th></tr></thead><tbody>{profiles.filter(item => item.profile_origin === 'official_candidate' && item.verification_status === 'pending').map(item => <tr key={item.id}><td>{item.name} · {item.policy_code} v{item.version}</td><td>{item.academic_year} · {item.school_level} · {item.grade} · {item.academic_track}</td><td>{item.regulation_reference} · {item.regulation_version}<div className="meta">سند: {item.source_document_name || '—'} · {item.source_document_size ? `${Math.ceil(item.source_document_size/1024)} KB` : ''}</div><div className="meta">SHA-256 محاسبه‌شده: {item.source_document_sha256}</div>{canReviewOfficial && <button className="btn btn-secondary" type="button" onClick={() => void downloadPolicyDocument(item)}>دریافت PDF رسمی</button>}<div className="meta">اعتبار: {item.valid_from || '—'} تا {item.valid_until || 'بدون تاریخ پایان'}</div><div className="meta">درس‌های مستند: {item.subject_catalog?.length || 0}</div></td><td>{canReviewOfficial ? <div className="inline-actions"><button className="btn btn-primary" type="button" disabled={saving} onClick={() => void verifyPolicy(item, 'approved')}>تأیید پس از تطبیق سند</button><button className="btn btn-danger" type="button" disabled={saving} onClick={() => void verifyPolicy(item, 'rejected')}>رد با دلیل</button></div> : 'تصمیم فقط توسط مدیر مدرسه/سازمان'}</td></tr>)}</tbody></table></div><p className="form-note">سند PDF خصوصی در سامانه نگهداری می‌شود و hash آن سمت سرور محاسبه می‌شود؛ ثبت hash یا تصمیم مدیر جای بررسی متن ابلاغی یا تأیید مرجع آموزش‌وپرورش را نمی‌گیرد. تأیید فقط توسط مدیر متفاوت از ایجادکننده انجام می‌شود؛ هیچ نگاشت رسمی سراسری seed نشده است.</p></div>}
      {canReviewOfficial && profiles.some(item => item.profile_origin === 'official_candidate' && item.source_document_name) && <div className="form-stack"><h3>آرشیو اسناد رسمی پروفایل‌ها</h3><div className="table-wrap"><table><thead><tr><th>پروفایل</th><th>وضعیت</th><th>مرجع/نسخه</th><th>SHA-256</th><th>سند</th></tr></thead><tbody>{profiles.filter(item => item.profile_origin === 'official_candidate' && item.source_document_name).map(item => <tr key={`source-${item.id}`}><td>{item.name} · {item.policy_code} v{item.version}</td><td>{item.verification_status}</td><td>{item.regulation_reference} · {item.regulation_version}</td><td>{item.source_document_sha256}</td><td><button className="btn btn-secondary" type="button" onClick={() => void downloadPolicyDocument(item)}>{item.source_document_name || 'دریافت PDF'}</button></td></tr>)}</tbody></table></div></div>}
    </section>}

    <section className="card">
      <div className="card-head"><div><h2>دفتر نمرهٔ کلاسی</h2><p>نمره‌ها tenant-scoped هستند؛ ذخیره با شمارهٔ نسخه محافظت می‌شود و تغییر وضعیت هر دانش‌آموز جداگانه ثبت می‌گردد.</p></div></div>
      <div className="form-grid">
        <label className="field"><span>کلاس</span><select className="input" value={selectedClass} onChange={e => { setSelectedClass(e.target.value); setSelectedAssessment(''); setAssessment(null); }}><option value="">انتخاب کنید</option>{classrooms.map(item => <option key={item.id} value={item.id}>{item.academic_year} · پایه {item.grade} · {item.section_name}</option>)}</select></label>
        <label className="field"><span>بازهٔ گزارش</span><select className="input" value={selectedPeriod} onChange={e => setSelectedPeriod(e.target.value)}><option value="">انتخاب کنید</option>{periods.map(item => <option key={item.id} value={item.id}>{item.academic_year} · {item.name}</option>)}</select></label>
      </div>
      {canEdit && <form className="form-stack" onSubmit={createAssessment}>
        <h3>ساخت ارزیابی</h3><div className="form-grid">
          <label className="field"><span>پروفایل نمره‌دهی</span><select className="input" required value={newAssessment.policy_profile_id} onChange={e => setNewAssessment({ ...newAssessment, policy_profile_id: e.target.value, component_code: '' })}><option value="">انتخاب کنید</option>{profiles.filter(p => p.status === 'active' && (p.profile_origin !== 'official_candidate' || p.verification_status === 'approved') && (!selectedClass || !classrooms.find(c => c.id === selectedClass) || p.academic_year === classrooms.find(c => c.id === selectedClass)?.academic_year)).map(p => <option key={p.id} value={p.id}>{p.name} · {p.policy_code} v{p.version} · {p.profile_origin === 'official_candidate' ? 'رسمی تأییدشده' : 'محلی/غیررسمی'}</option>)}</select></label>
          <label className="field"><span>کد مؤلفه</span><select className="input" required value={newAssessment.component_code} onChange={e => setNewAssessment({ ...newAssessment, component_code: e.target.value })}><option value="">انتخاب کنید</option>{components.map((component: AnyRow) => <option key={component.code} value={component.code}>{component.label} ({component.code})</option>)}</select></label>
          {selectedPolicyProfile?.profile_origin === 'official_candidate' ? <label className="field"><span>درس از نگاشت رسمیِ تأییدشده</span><select className="input" required value={newAssessment.subject_code} onChange={e => { const selected = officialSubjects.find((subject: AnyRow) => subject.code === e.target.value); setNewAssessment({ ...newAssessment, subject_code: selected?.code || '', subject_name: selected?.label || '' }); }}><option value="">انتخاب کنید</option>{officialSubjects.map((subject: AnyRow) => <option key={subject.code} value={subject.code}>{subject.label} · {subject.code}</option>)}</select></label> : <><label className="field"><span>کد درس (محلی)</span><input className="input" required value={newAssessment.subject_code} onChange={e => setNewAssessment({ ...newAssessment, subject_code: e.target.value })}/></label><label className="field"><span>نام درس (محلی)</span><input className="input" required value={newAssessment.subject_name} onChange={e => setNewAssessment({ ...newAssessment, subject_name: e.target.value })}/></label></>}
          <label className="field"><span>عنوان ارزیابی</span><input className="input" required value={newAssessment.title} onChange={e => setNewAssessment({ ...newAssessment, title: e.target.value })}/></label>
          <label className="field"><span>حداکثر نمرهٔ این ارزیابی</span><input className="input" required type="number" min="0.01" step="0.01" value={newAssessment.maximum_score} onChange={e => setNewAssessment({ ...newAssessment, maximum_score: e.target.value })}/></label>
        </div><button className="btn btn-primary" disabled={saving || !selectedClass || !selectedPeriod}>ساخت پیش‌نویس</button>
      </form>}
      <div className="table-wrap"><table><thead><tr><th>ارزیابی</th><th>درس / مؤلفه</th><th>بازه</th><th>وضعیت</th><th>انتخاب</th></tr></thead><tbody>{assessments.map(item => <tr key={item.id}><td>{item.title}</td><td>{item.subject_name} · {item.component_code}</td><td>{item.report_period?.name}</td><td>{stateName[item.status] || item.status} · نسخه {item.revision}</td><td><button className="btn btn-secondary" onClick={() => void loadEntries(item.id)}>باز کردن دفتر</button></td></tr>)}{!assessments.length && <tr><td colSpan={5}>ارزیابی‌ای برای این کلاس و بازه وجود ندارد.</td></tr>}</tbody></table></div>
    </section>

    {assessment && <section className="card">
      <div className="card-head"><div><h2>{assessment.title}</h2><p>{assessment.classroom?.section_name} · {assessment.subject_name} · سقف {assessment.maximum_score} · {stateName[assessment.status]}</p></div></div>
      {assessment.status === 'draft' && canEdit ? <><div className="table-wrap"><table><thead><tr><th>دانش‌آموز</th><th>شماره</th><th>وضعیت نمره</th><th>نمره</th><th>یادداشت معلم</th></tr></thead><tbody>{students.map((student, index) => <tr key={student.id}><td>{student.name}</td><td>{student.student_number}</td><td><select className="input" value={student.mark_status} onChange={e => setStudents(items => items.map((row, i) => i === index ? { ...row, mark_status: e.target.value, score: e.target.value === 'scored' ? row.score : '' } : row))}>{Object.entries(markName).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></td><td><input className="input" type="number" min="0" max={assessment.maximum_score} step="0.01" disabled={student.mark_status !== 'scored'} value={student.score} onChange={e => setStudents(items => items.map((row, i) => i === index ? { ...row, score: e.target.value } : row))}/></td><td><input className="input" maxLength={1000} value={student.teacher_note} onChange={e => setStudents(items => items.map((row, i) => i === index ? { ...row, teacher_note: e.target.value } : row))}/></td></tr>)}</tbody></table></div><div className="inline-actions"><button className="btn btn-primary" disabled={saving || students.length === 0} onClick={() => void saveEntries()}>ذخیره نمره‌ها</button><button className="btn btn-secondary" disabled={saving || students.length === 0} onClick={() => void submitAssessment()}>ارسال برای انتشار</button></div></> : <div className="inline-actions">{canManage && assessment.status === 'submitted' && <button className="btn btn-primary" disabled={saving} onClick={() => void publishAssessment()}>انتشار</button>}{canManage && <button className="btn btn-danger" disabled={saving} onClick={() => void reopenAssessment()}>بازگشایی با ذکر دلیل</button>}</div>}
    </section>}

    <section className="card">
      <div className="card-head"><div><h2>پیش‌نمایش و انتشار نسخهٔ کارنامه</h2><p>فقط ارزیابی‌های منتشرشده محاسبه می‌شوند. خانه‌های خالی، غیبت یا وضعیت ارزیابی‌نشده صفر نمی‌شوند؛ انتشار نسخهٔ کارنامهٔ ناقص مجاز نیست.</p></div></div>
      <div className="form-grid"><label className="field"><span>کد درس</span><input className="input" value={subjectCode} onChange={e => setSubjectCode(e.target.value)}/></label><div className="field"><span>&nbsp;</span><button className="btn btn-secondary" disabled={!selectedClass || !selectedPeriod || !subjectCode.trim()} onClick={() => void calculateReport()}>محاسبهٔ پیش‌نمایش</button></div></div>
      {report && <>{report.status === 'no_published_assessments' ? <div className="form-note">برای این درس و بازه ارزیابی منتشرشده‌ای وجود ندارد.</div> : <><p className="form-note">{report.profile?.name} · نسخهٔ سیاست {report.profile?.version} · {report.profile?.origin === 'official_candidate' && report.profile?.verification_status === 'approved' ? 'پروفایل رسمیِ تأییدشده' : 'پروفایل سفارشی مدرسه؛ غیررسمی'} · مرجع: {report.profile?.regulation_reference || 'ندارد'} · SHA-256: {report.profile?.source_document_sha256 || 'ندارد'} · اعتبار: {report.profile?.valid_from || 'نامشخص'} تا {report.profile?.valid_until || 'بدون پایان'} · {report.period} · {report.assessment_count} ارزیابی {report.status === 'published' ? `· نسخهٔ کارنامهٔ تأیید و منتشرشده ${publishedVersion ?? ''}` : report.status === 'pending_review' ? `· نسخهٔ ${publishedVersion ?? ''} در انتظار بازبینی مستقل` : 'منتشرشده'}</p><div className="table-wrap"><table><thead><tr><th>دانش‌آموز</th>{Object.entries(report.rows?.[0]?.components || {}).map(([code, item]: any) => <th key={code}>{item.label} ({item.weight})</th>)}<th>نمرهٔ محاسبه‌شده</th><th>قبولی</th></tr></thead><tbody>{(report.rows || []).map((row: AnyRow) => <tr key={row.student_id}><td>{row.student_name} · {row.student_number}</td>{Object.entries(row.components || {}).map(([code, item]: any) => <td key={code}>{item.score ?? 'نیازمند تکمیل'}</td>)}<td>{row.calculated_score ?? `ناقص: ${(row.missing_components || []).join(', ')}`}</td><td>{row.pass_status === null ? '—' : row.pass_status ? 'قبول' : 'نیازمند بررسی'}</td></tr>)}</tbody></table></div>{reportPrintRows.length>0&&<div className="inline-actions no-print"><button className="btn btn-secondary" type="button" onClick={printCurrentReport}>چاپ / ذخیره PDF راست‌چین</button></div>}{canManage && report.status === 'calculated' && <button className="btn btn-primary no-print" disabled={saving} onClick={() => void publishReport()}>ارسال برای بازبینی مستقل</button>}</>}</>}
      <div className="form-note">نسخه‌های منتشرشده تغییر یا حذف نمی‌شوند؛ اصلاح نمره و انتشار مجدد، نسخهٔ جدیدی می‌سازد و نسخه‌های قبلی برای ممیزی حفظ می‌شوند.</div>
      {snapshots.length > 0 && <><h3>تاریخچهٔ نسخه‌های کارنامه</h3><div className="table-wrap"><table><thead><tr><th>نسخه</th><th>تاریخ انتشار</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>{snapshots.map(snapshot => <tr key={snapshot.id}><td>{snapshot.version}</td><td>{formatDateTime24(snapshot.published_at)}</td><td>{snapshot.review_status === 'approved' ? 'تأیید و منتشرشده' : snapshot.review_status === 'rejected' ? 'ردشده؛ نیازمند نسخهٔ اصلاحی' : 'در انتظار بازبینی مستقل'}</td><td><div className="inline-actions"><button className="btn btn-secondary" onClick={() => void viewSnapshot(snapshot.id)}>بازکردن snapshot</button>{snapshot.review_status === 'approved' && <button className="btn btn-secondary" onClick={() => void downloadSnapshotXlsx(snapshot)}>دریافت Excel راست‌چین</button>}{snapshot.can_review && canManage && <><button className="btn btn-primary" onClick={() => void reviewSnapshot(snapshot, 'approved')}>تأیید و انتشار</button><button className="btn btn-danger" onClick={() => void reviewSnapshot(snapshot, 'rejected')}>رد با دلیل</button></>}</div></td></tr>)}</tbody></table></div></>}
    </section>
  {reportPrintRows.length>0&&<PrintableReport title={`کارنامهٔ ${report?.subject_name||report?.subject_code||''}`} columns={reportPrintColumns} rows={reportPrintRows} details={[report?.period||'',report?.status==='published'?'نسخهٔ منتشرشده':report?.status==='pending_review'?'در انتظار بازبینی':'پیش‌نمایش']}/>}</>;
}
