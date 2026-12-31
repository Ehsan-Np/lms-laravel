import { formatDateTime24 } from './time24';
type Column = { key: string; label: string };
const statusLabels: Record<string, string> = {
  active: 'فعال', approved: 'تأییدشده', archived: 'بایگانی‌شده', cancelled: 'لغوشده', changes_requested: 'نیازمند اصلاح',
  closed: 'بسته‌شده', excused: 'موجه', graded: 'تصحیح‌شده', in_progress: 'در حال انجام', locked: 'قفل‌شده',
  open: 'باز', partial: 'پرداخت بخشی', paid: 'پرداخت‌شده', pending: 'در انتظار', pending_grading: 'در انتظار تصحیح',
  processing: 'در حال پردازش', published: 'منتشرشده', rejected: 'ردشده', submitted: 'ثبت‌شده', suspended: 'معلق',
  unlocked: 'باز', unpaid: 'پرداخت‌نشده', present: 'حاضر', absent: 'غایب', late: 'تأخیر', neutral: 'خنثی',
};
const number = new Intl.NumberFormat('fa-IR');
function format(value: any): string {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'boolean') return value ? 'بله' : 'خیر';
  if (typeof value === 'number') return number.format(value);
  if (value instanceof Date) return formatDateTime24(value);
  if (typeof value === 'object') return JSON.stringify(value, null, 2);
  const text = String(value);
  if (/^\d{4}-\d{2}-\d{2}$/.test(text)) {
    const date = new Date(`${text}T12:00:00Z`);
    if (!Number.isNaN(date.getTime())) return new Intl.DateTimeFormat('fa-IR', { dateStyle: 'medium', timeZone: 'UTC' }).format(date);
  }
  if (/^\d{4}-\d{2}-\d{2}T/.test(text)) {
    const date = new Date(text);
    if (!Number.isNaN(date.getTime())) return formatDateTime24(date);
  }
  return statusLabels[text] || text;
}

export function formatReportDate(value: string): string {
  if (!/^\\d{4}-\\d{2}-\\d{2}$/.test(value)) return value;
  const date = new Date(`${value}T12:00:00Z`);
  return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat('fa-IR', { dateStyle: 'long', timeZone: 'UTC' }).format(date);
}

export function printCurrentReport(): void {
  document.body.classList.add('report-print-mode');
  const clean = () => document.body.classList.remove('report-print-mode');
  window.addEventListener('afterprint', clean, { once: true });
  window.print();
  window.setTimeout(clean, 20000);
}

export default function PrintableReport({ title, columns, rows, details = [] }: {
  title: string; columns: Column[]; rows: Record<string, any>[]; details?: string[];
}) {
  if (!columns.length) return null;
  return <section className="printable-report" dir="rtl" aria-label={`نسخهٔ چاپی ${title}`}>
    <header className="print-report-header"><h1>{title}</h1><p>سامانهٔ مدیریت آموزش · گزارش خواندنی و راست‌چین</p>{details.filter(Boolean).length > 0 && <div className="print-report-details">{details.filter(Boolean).map((detail, i) => <span key={i}>{detail}</span>)}</div>}</header>
    <table><thead><tr>{columns.map(column => <th key={column.key}>{column.label}</th>)}</tr></thead><tbody>
      {rows.map((row, index) => <tr key={String(row.id ?? row.student_id ?? row.student_number ?? index)}>{columns.map(column => <td key={column.key} dir={/(_id|hash|key|code)$/.test(column.key) ? 'ltr' : undefined}>{format(row[column.key])}</td>)}</tr>)}
    </tbody></table>
    <footer className="print-report-footer">تعداد ردیف‌ها: {number.format(rows.length)} · زمان چاپ: {formatDateTime24(new Date())}</footer>
  </section>;
}
