import { formatDateTime24 } from './time24';
import { useCallback, useEffect, useState } from 'react';
import { downloadMyGradeReportXlsx, schoolApi } from './api';
import PrintableReport, { printCurrentReport } from './PrintableReport';

type ReportItem = { id: string; version: number; published_at: string; report: Record<string, any> };
type Props = { role: string; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
const errorText = (error: any) => {
  const messages = error?.details && typeof error.details === 'object' ? Object.values(error.details).flat() : [];
  return (messages.find((item: any) => typeof item === 'string') as string | undefined) || error?.message || 'دریافت کارنامه‌ها انجام نشد.';
};

export default function MyGradeReports({ role, flash }: Props) {
  const [reports, setReports] = useState<ReportItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [selected, setSelected] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response: any = await schoolApi.myGradeReports();
      const items = Array.isArray(response?.data) ? response.data : [];
      setReports(items);
      setSelected(current => items.some((item: ReportItem) => item.id === current) ? current : items[0]?.id || '');
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setLoading(false); }
  }, [flash]);

  useEffect(() => { void load(); }, [load]);
  const report = reports.find(item => item.id === selected);
  const printColumns = report?.report?.rows?.[0] ? [
    { key: 'student_name', label: 'نام دانش‌آموز' }, { key: 'student_number', label: 'شناسهٔ دانش‌آموزی' },
    ...Object.entries(report.report.rows[0].components || {}).map(([code, component]: any) => ({ key: `component_${code}`, label: component.label || code })),
    { key: 'calculated_score', label: 'نمرهٔ نهایی' }, { key: 'pass_status', label: 'وضعیت قبولی' },
  ] : [];
  const printRows = (report?.report?.rows || []).map((row: any) => {
    const output: Record<string, any> = { student_name: row.student_name, student_number: row.student_number };
    Object.entries(row.components || {}).forEach(([code, component]: any) => { output[`component_${code}`] = component.score ?? '—'; });
    output.calculated_score = row.calculated_score ?? '—';
    output.pass_status = row.pass_status === null ? '—' : row.pass_status ? 'قبول' : 'نیازمند بررسی';
    return output;
  });
  const downloadXlsx = async (item: ReportItem) => {
    try {
      const blob = await downloadMyGradeReportXlsx(item.id);
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `کارنامه-نسخه-${item.version}.xlsx`;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (error) { flash(errorText(error), 'error'); }
  };

  return <>
    <section className="card">
      <div className="card-head"><div><h2>کارنامه‌های منتشرشدهٔ من</h2><p>{role === 'guardian' ? 'فقط کارنامهٔ فرزندان دارای پیوند فعال در این سازمان نمایش داده می‌شود.' : 'فقط کارنامه‌های منتشرشدهٔ متعلق به حساب دانش‌آموز شما نمایش داده می‌شود.'} نسخه‌های منتشرشده ثابت می‌مانند؛ برای اصلاح، مدرسه نسخهٔ تازه صادر می‌کند.</p></div><button className="btn btn-secondary" onClick={() => void load()} disabled={loading}>بارگذاری دوباره</button></div>
      {loading ? <div className="loading"><span className="spinner"/>در حال دریافت کارنامه‌ها…</div> : reports.length === 0 ? <div className="empty"><span>◌</span><p>هنوز کارنامهٔ منتشرشده‌ای برای شما ثبت نشده است.</p></div> : <div className="form-grid">
        <label className="field"><span>انتخاب نسخه</span><select className="input" value={selected} onChange={event => setSelected(event.target.value)}>{reports.map(item => <option key={item.id} value={item.id}>{item.report.period} · {item.report.subject_code} · نسخهٔ {item.version} · {new Date(item.published_at).toLocaleDateString('fa-IR')}</option>)}</select></label>
        {report && <div className="field"><span>دریافت نسخه</span><div className="form-grid"><button className="btn btn-primary" onClick={() => void downloadXlsx(report)}>دریافت Excel راست‌چین</button><button className="btn btn-secondary" onClick={printCurrentReport}>چاپ / ذخیره PDF راست‌چین</button></div></div>}
      </div>}
    </section>

    {report && <section className="card" id="my-grade-report">
      <div className="card-head"><div><h2>{report.report.period} · {report.report.subject_code}</h2><p>نسخهٔ ثابت {report.version} · انتشار {formatDateTime24(report.published_at)} · سیاست نمره‌دهی {report.report.profile?.name} (نسخهٔ {report.report.profile?.version})</p></div></div>
      <div className="table-wrap"><table><thead><tr><th>دانش‌آموز</th>{Object.entries(report.report.rows?.[0]?.components || {}).map(([code, component]: any) => <th key={code}>{component.label}</th>)}<th>نمرهٔ نهایی</th><th>وضعیت قبولی</th></tr></thead><tbody>{(report.report.rows || []).map((row: any) => <tr key={row.student_id}><td>{row.student_name} · {row.student_number}</td>{Object.entries(row.components || {}).map(([code, component]: any) => <td key={code}>{component.score ?? '—'}</td>)}<td>{row.calculated_score ?? '—'}</td><td>{row.pass_status === null ? '—' : row.pass_status ? 'قبول' : 'نیازمند بررسی'}</td></tr>)}</tbody></table></div>
      <p className="form-note">این snapshot تغییرناپذیر است. اگر نمره‌ای اصلاح شده باشد، نسخهٔ بعدی جداگانه منتشر می‌شود و نسخهٔ قبلی در تاریخچه باقی می‌ماند.</p>
    </section>}

  {report&&printRows.length>0&&<PrintableReport title={`کارنامهٔ ${report.report.subject_code||''}`} columns={printColumns} rows={printRows} details={[report.report.period||'',`نسخهٔ ${report.version}`,`انتشار: ${new Date(report.published_at).toLocaleDateString('fa-IR')}`]}/>}</>;
}
