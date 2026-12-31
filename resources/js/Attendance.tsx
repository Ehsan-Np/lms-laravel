import { useCallback, useEffect, useRef, useState } from 'react';
import { api, schoolApi } from './api';
import RepeatedAbsencePolicy from './RepeatedAbsencePolicy';
import AttendanceStatusSettings from './AttendanceStatusSettings';
import PrintableReport, { formatReportDate, printCurrentReport } from './PrintableReport';

type Row = Record<string, any>;
type Props = { role: string; canManage: boolean; canCorrect: boolean; canManagePolicy: boolean; canViewPolicy: boolean; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
const fa = (value: any) => value == null ? '—' : new Intl.NumberFormat('fa-IR').format(Number(value));
const today = () => { const now = new Date(); return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
const builtinStatuses: [string, string][] = [['unmarked', 'ثبت‌نشده'], ['present', 'حاضر'], ['absent', 'غایب'], ['late', 'با تأخیر'], ['excused', 'موجه']];

export default function Attendance({ role, canManage, canCorrect, canManagePolicy, canViewPolicy, flash }: Props) {
  const selfView = ['student', 'guardian'].includes(role) && !canManage;
  const [classrooms, setClassrooms] = useState<Row[]>([]);
  const [classroomId, setClassroomId] = useState('');
  const [attendanceDate, setAttendanceDate] = useState(today());
  const [period, setPeriod] = useState('0');
  const [periodLabel, setPeriodLabel] = useState('');
  const [roster, setRoster] = useState<Row[]>([]);
  const [customStatuses, setCustomStatuses] = useState<Row[]>([]);
  const [session, setSession] = useState<Row | null>(null);
  const [history, setHistory] = useState<Row[]>([]);
  const [historyPage, setHistoryPage] = useState(1);
  const [historyLastPage, setHistoryLastPage] = useState(1);
  const [reportFrom, setReportFrom] = useState(`${today().slice(0, 8)}01`);
  const [reportTo, setReportTo] = useState(today());
  const [reportClassroomId, setReportClassroomId] = useState('');
  const [reportPeriod, setReportPeriod] = useState('');
  const [reportRows, setReportRows] = useState<Row[]>([]);
  const [reportPage, setReportPage] = useState(1);
  const [reportLastPage, setReportLastPage] = useState(1);
  const [reportLoading, setReportLoading] = useState(false);
  const [appliedReportFilters, setAppliedReportFilters] = useState<{from:string;to:string;classroom_id?:string;period_number?:string}|null>(null);
  const [printReport, setPrintReport] = useState<{title:string;columns:{key:string;label:string}[];rows:Row[];total:number}|null>(null);
  const [correctionReason, setCorrectionReason] = useState('');
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);
  const rollRequest = useRef(0);
  const flashRef = useRef(flash);
  useEffect(() => { flashRef.current = flash; }, [flash]);

  const loadRoll = useCallback(async () => {
    const requestId = ++rollRequest.current;
    if (!classroomId || selfView) { setRoster([]); setCustomStatuses([]); setSession(null); setLoading(false); return; }
    setLoading(true);
    setRoster([]);
    setSession(null);
    setCorrectionReason('');
    try {
      const result = await api<any>(`/attendance/roll?classroom_id=${encodeURIComponent(classroomId)}&attendance_date=${encodeURIComponent(attendanceDate)}&period_number=${encodeURIComponent(period)}`);
      if (requestId !== rollRequest.current) return;
      setRoster(result.students || []);
      setCustomStatuses(result.status_definitions || []);
      setSession(result.session || null);
      setPeriodLabel(result.session?.period_label || '');
      setCorrectionReason('');
    } catch (error: any) { if (requestId === rollRequest.current) flashRef.current(error?.message || 'بارگذاری فهرست حضورغیاب ناموفق بود.', 'error'); }
    finally { if (requestId === rollRequest.current) setLoading(false); }
  }, [classroomId, attendanceDate, period, selfView]);

  useEffect(() => {
    if (selfView) {
      setLoading(true);
      schoolApi.myAttendance(historyPage).then((result: any) => { setHistory(result?.data || []); setHistoryLastPage(Number(result?.last_page || 1)); }).catch((error: any) => flashRef.current(error?.message || 'بارگذاری سوابق ناموفق بود.', 'error')).finally(() => setLoading(false));
      return;
    }
    schoolApi.attendanceClassrooms().then((result: any) => {
      const list = Array.isArray(result?.data) ? result.data : [];
      setClassrooms(list);
      setClassroomId(current => current || list[0]?.id || '');
    }).catch((error: any) => flashRef.current(error?.message || 'بارگذاری کلاس‌ها ناموفق بود.', 'error'));
  }, [selfView, historyPage]);

  useEffect(() => { void loadRoll(); }, [loadRoll]);

  const setStatus = (studentId: string, status: string) => setRoster(current => current.map(student => student.id === studentId ? { ...student, status } : student));
  const save = async (targetStatus: 'draft' | 'submitted') => {
    if (!classroomId) return;
    setSaving(true);
    try {
      const result = await api<any>('/attendance/roll', {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ classroom_id: classroomId, attendance_date: attendanceDate, period_number: Number(period), period_label: periodLabel || null, status: targetStatus, correction_reason: correctionReason || null, records: roster.map(student => ({ student_id: student.id, status: student.status || 'unmarked' })) }),
      });
      setSession(result.session);
      setCorrectionReason('');
      flash(targetStatus === 'submitted' ? 'حضورغیاب ثبت نهایی شد.' : 'پیش‌نویس حضورغیاب ذخیره شد.');
      await loadRoll();
    } catch (error: any) { flash(error?.message || 'ذخیرهٔ حضورغیاب ناموفق بود.', 'error'); }
    finally { setSaving(false); }
  };

  const runReport = async (page = 1) => {
    if (!reportFrom || !reportTo || reportFrom > reportTo) { flash('بازهٔ تاریخ گزارش را بررسی کنید.', 'error'); return; }
    setReportLoading(true);
    try {
      const filters = { from: reportFrom, to: reportTo, classroom_id: reportClassroomId || undefined, period_number: reportPeriod };
      const result: any = await schoolApi.attendanceReport({ ...filters, page });
      if (page === 1) setAppliedReportFilters(filters);
      setReportRows(result?.data || []);
      setReportPage(Number(result?.current_page || 1));
      setReportLastPage(Number(result?.last_page || 1));
    } catch (error: any) { flash(error?.message || 'دریافت گزارش حضورغیاب ناموفق بود.', 'error'); }
    finally { setReportLoading(false); }
  };

  const exportAttendanceReport = async () => {
    if (!appliedReportFilters) return;
    setReportLoading(true);
    try { const blob=await schoolApi.downloadAttendanceReportXlsx(appliedReportFilters); const url=URL.createObjectURL(blob); const link=document.createElement('a'); link.href=url; link.download='گزارش-حضور-و-غیاب.xlsx'; link.click(); window.setTimeout(()=>URL.revokeObjectURL(url),1000); flash('فایل Excel راست‌چین گزارش حضورغیاب دریافت شد.'); }
    catch(error:any){flash(error?.message||'خروجی Excel آماده نشد.','error')}
    finally{setReportLoading(false)}
  };
  const printAttendanceReport = async () => {
    if (!appliedReportFilters) return;
    setReportLoading(true);
    try { const result:any=await schoolApi.attendanceReportPrintData(appliedReportFilters); setPrintReport({title:result.title,columns:result.columns||[],rows:result.rows||[],total:Number(result.total||0)}); }
    catch(error:any){flash(error?.message||'گزارش چاپی آماده نشد.','error')}
    finally{setReportLoading(false)}
  };
  useEffect(()=>{if(!printReport)return;const timer=window.setTimeout(()=>{printCurrentReport()},180);return()=>window.clearTimeout(timer)},[printReport]);

  if (selfView) return <section className="card"><header className="card-head"><div><h2>سوابق حضور و غیاب</h2><p>سوابق نهایی‌شدهٔ دانش‌آموزان مرتبط با حساب شما</p></div></header>{loading ? <p>در حال بارگذاری…</p> : history.length ? <div className="table-wrap"><table><thead><tr><th>تاریخ</th><th>دانش‌آموز</th><th>کلاس</th><th>زنگ</th><th>وضعیت</th></tr></thead><tbody>{history.map(record => <tr key={record.id}><td>{record.session?.attendance_date || '—'}</td><td>{record.student ? `${record.student.first_name || ''} ${record.student.last_name || ''}` : '—'}</td><td>{record.session?.classroom ? `${record.session.classroom.grade || ''} ${record.session.classroom.section_name || ''}` : '—'}</td><td>{record.session?.period_label || (Number(record.session?.period_number) ? `زنگ ${fa(record.session.period_number)}` : 'کل روز')}</td><td>{record.status_label || builtinStatuses.find(([key]) => key === record.status)?.[1] || record.status}</td></tr>)}</tbody></table></div> : <p className="empty">هنوز سابقهٔ نهایی‌شده‌ای برای نمایش نیست.</p>}{historyLastPage > 1 && <div className="pagination"><span>صفحهٔ {fa(historyPage)} از {fa(historyLastPage)}</span><div><button className="btn btn-secondary" disabled={historyPage <= 1 || loading} onClick={() => setHistoryPage(page => page - 1)}>جدیدتر</button><button className="btn btn-secondary" disabled={historyPage >= historyLastPage || loading} onClick={() => setHistoryPage(page => page + 1)}>قدیمی‌تر</button></div></div>}</section>;

  const submitted = session?.status === 'submitted';
  const locked = !canManage || (submitted && !canCorrect);
  const counts = roster.reduce((result: Record<string, number>, student) => { const status = student.status || 'unmarked'; result[status] = (result[status] || 0) + 1; return result; }, {});
  const selectableStatuses = [...builtinStatuses, ...customStatuses.map(item => [item.code, item.label] as [string, string])];
  return <><section className="card"><header className="card-head"><div><h2>ثبت حضور و غیاب</h2><p>فهرست بر اساس عضویت فعال دانش‌آموزان در تاریخ انتخاب‌شده</p></div><span className={`status ${submitted ? 'status-active' : 'status-draft'}`}>{submitted ? 'نهایی‌شده' : 'پیش‌نویس'}</span></header>
    <div className="form-grid">
      <label className="field"><span>کلاس</span><select className="input" disabled={saving} value={classroomId} onChange={event => setClassroomId(event.target.value)}><option value="">انتخاب کلاس</option>{classrooms.map(item => <option key={item.id} value={item.id}>{item.label}</option>)}</select></label>
      <label className="field"><span>تاریخ</span><input className="input" type="date" disabled={saving} value={attendanceDate} onChange={event => setAttendanceDate(event.target.value)} /></label>
      <label className="field"><span>شمارهٔ زنگ (صفر = کل روز)</span><input className="input" type="number" min="0" max="30" disabled={saving} value={period} onChange={event => setPeriod(event.target.value)} /></label>
      <label className="field"><span>عنوان زنگ (اختیاری)</span><input className="input" maxLength={60} disabled={saving} value={periodLabel} onChange={event => setPeriodLabel(event.target.value)} placeholder="مثلاً زنگ اول" /></label>
    </div>
    {submitted && canCorrect && <label className="field"><span>دلیل اصلاح ثبت نهایی (الزامی)</span><input className="input" maxLength={500} disabled={saving} value={correctionReason} onChange={event => setCorrectionReason(event.target.value)} /></label>}
    {roster.length > 0 && <p className="form-note">دانش‌آموزان: {fa(roster.length)} · حاضر: {fa(counts.present || 0)} · غایب: {fa(counts.absent || 0)} · تأخیر: {fa(counts.late || 0)} · موجه: {fa(counts.excused || 0)}{customStatuses.filter(item => counts[item.code]).map(item => <span key={item.code}> · {item.label}: {fa(counts[item.code])}</span>)}</p>}
    {loading ? <p>در حال بارگذاری فهرست…</p> : roster.length ? <div className="table-wrap"><table><thead><tr><th>دانش‌آموز</th><th>شمارهٔ دانش‌آموزی</th><th>وضعیت</th></tr></thead><tbody>{roster.map(student => <tr key={student.id}><td>{student.name}</td><td>{student.student_number || '—'}</td><td><select className="input" value={student.status || 'unmarked'} disabled={locked || saving} onChange={event => setStatus(student.id, event.target.value)}>{selectableStatuses.map(([key, label]) => { const definition = customStatuses.find(item => item.code === key); const outsideValidity = Boolean(definition && (definition.effective_from > attendanceDate || (definition.effective_until && definition.effective_until < attendanceDate))); const disabledHistorical = Boolean(definition && (definition.status !== 'active' || outsideValidity) && student.status !== key); return <option key={key} value={key} disabled={disabledHistorical}>{label}{disabledHistorical ? ' · بازنشسته' : ''}</option>; })}</select></td></tr>)}</tbody></table></div> : <p className="empty">{classrooms.length ? 'برای این کلاس و تاریخ دانش‌آموز فعالی پیدا نشد.' : 'کلاس مجازی برای حضورغیاب در دسترس نیست.'}</p>}
    {roster.length > 0 && !locked && <div className="inline-actions">{!submitted && <button className="btn btn-secondary" disabled={saving} onClick={() => void save('draft')}>{saving ? 'در حال ذخیره…' : 'ذخیرهٔ پیش‌نویس'}</button>}<button className="btn btn-primary" disabled={saving || roster.some(student => !student.status || student.status === 'unmarked') || (submitted && !correctionReason.trim())} onClick={() => void save('submitted')}>{submitted ? 'ذخیرهٔ اصلاح' : 'ثبت نهایی'}</button></div>}
  </section>
  <section className="card"><header className="card-head"><div><h2>گزارش تجمیعی حضور و غیاب</h2><p>فقط ثبت‌های نهایی‌شده در کلاس‌های مجاز شما؛ شمارش غیبت بر اساس جلسه است و روزهای متمایز غیبت جداگانه نشان داده می‌شود.</p></div>{appliedReportFilters&&<div className="inline-actions no-print"><button className="btn btn-secondary" disabled={reportLoading} onClick={()=>void exportAttendanceReport()}>دریافت Excel راست‌چین</button><button className="btn btn-secondary" disabled={reportLoading} onClick={()=>void printAttendanceReport()}>چاپ / ذخیره PDF راست‌چین</button></div>}</header>
    <div className="form-grid"><label className="field"><span>از تاریخ</span><input className="input" type="date" value={reportFrom} max={reportTo} onChange={event => setReportFrom(event.target.value)}/></label><label className="field"><span>تا تاریخ</span><input className="input" type="date" min={reportFrom} value={reportTo} onChange={event => setReportTo(event.target.value)}/></label><label className="field"><span>کلاس</span><select className="input" value={reportClassroomId} onChange={event => setReportClassroomId(event.target.value)}><option value="">همهٔ کلاس‌های مجاز</option>{classrooms.map(item => <option key={item.id} value={item.id}>{item.label}</option>)}</select></label><label className="field"><span>محدودهٔ زنگ</span><select className="input" value={reportPeriod} onChange={event => setReportPeriod(event.target.value)}><option value="">همهٔ زنگ‌ها</option><option value="0">کل روز</option>{Array.from({length:30}, (_, index) => index + 1).map(value => <option key={value} value={value}>{`زنگ ${fa(value)}`}</option>)}</select></label></div>
    <div className="inline-actions"><button className="btn btn-primary" disabled={reportLoading || !classrooms.length} onClick={() => void runReport(1)}>{reportLoading ? 'در حال تهیهٔ گزارش…' : 'تهیهٔ گزارش'}</button></div>
    {reportLoading ? <p>در حال دریافت گزارش…</p> : reportRows.length ? <div className="table-wrap"><table><thead><tr><th>دانش‌آموز</th><th>شماره</th><th>کلاس</th><th>جلسه‌های ثبت‌شده</th><th>غیبت (جلسه)</th><th>روزهای غیبت</th><th>تأخیر</th><th>موجه</th><th>حاضر</th><th>خنثی/سایر</th><th>وضعیت‌های سفارشی</th></tr></thead><tbody>{reportRows.map(row => <tr key={`${row.classroom_id}-${row.student_id}`}><td>{row.first_name} {row.last_name}</td><td>{row.student_number || '—'}</td><td>{row.grade || '—'} · {row.section_name || '—'}</td><td>{fa(row.recorded_sessions)}</td><td>{fa(row.absent_count)}</td><td>{fa(row.absent_days)}</td><td>{fa(row.late_count)}</td><td>{fa(row.excused_count)}</td><td>{fa(row.present_count)}</td><td>{fa(row.neutral_count)}</td><td>{(row.custom_status_counts || []).map((item: Row) => `${item.label}: ${fa(item.count)}`).join(' · ') || '—'}</td></tr>)}</tbody></table></div> : <p className="empty">{classrooms.length ? 'بازه را انتخاب و گزارش را تهیه کنید؛ فقط داده‌های نهایی‌شده نمایش داده می‌شوند.' : 'کلاس مجازی برای گزارش در دسترس نیست.'}</p>}
    {reportLastPage > 1 && <div className="pagination"><span>صفحهٔ {fa(reportPage)} از {fa(reportLastPage)}</span><div><button className="btn btn-secondary" disabled={reportPage <= 1 || reportLoading} onClick={() => void runReport(reportPage - 1)}>قبلی</button><button className="btn btn-secondary" disabled={reportPage >= reportLastPage || reportLoading} onClick={() => void runReport(reportPage + 1)}>بعدی</button></div></div>}
  </section><RepeatedAbsencePolicy canManage={canManagePolicy} canView={canViewPolicy} canEraseSensitive={['organization_admin','school_manager','platform_admin'].includes(role)} flash={flash}/>{canManage && <AttendanceStatusSettings flash={flash}/>}{printReport&&<PrintableReport title={printReport.title} columns={printReport.columns} rows={printReport.rows} details={[`تعداد دانش‌آموز/کلاس: ${fa(printReport.total)}`,appliedReportFilters?`بازه: ${formatReportDate(appliedReportFilters.from)} تا ${formatReportDate(appliedReportFilters.to)}`:'',appliedReportFilters?.period_number?`زنگ: ${fa(appliedReportFilters.period_number)}`:'']}/>}</>;
}

