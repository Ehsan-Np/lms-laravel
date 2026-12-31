import { formatDateTime24 } from './time24';
import { type FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { schoolApi } from './api';

type Policy = {
  enabled: boolean; lookback_days: number; threshold: number; threshold_mode: 'count' | 'percentage'; percentage_threshold: number | null; escalation_rules: { minimum_value: number; action: 'report_only' | 'notify_guardian' | 'notify_school_manager' | 'notify_both' }[]; measurement_unit: 'days' | 'sessions'; scope_mode: 'classroom' | 'grade' | 'student';
  count_excused: boolean; count_late: boolean; late_weight: number | string; follow_up_action: 'report_only' | 'notify_guardian' | 'notify_school_manager' | 'notify_both'; cooldown_days: number; configured?: boolean;
};
type Props = { canManage: boolean; canView: boolean; canEraseSensitive: boolean; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
type Row = Record<string, any>;
const defaultPolicy: Policy = { enabled: false, lookback_days: 30, threshold: 3, threshold_mode: 'count', percentage_threshold: null, escalation_rules: [], measurement_unit: 'days', scope_mode: 'classroom', count_excused: false, count_late: true, late_weight: 0.5, follow_up_action: 'report_only', cooldown_days: 7 };
const fa = (value: unknown) => new Intl.NumberFormat('fa-IR').format(Number(value || 0));
const errorText = (error: any) => {
  const messages = error?.details && typeof error.details === 'object' ? Object.values(error.details).flat() : [];
  return (messages.find((value: any) => typeof value === 'string') as string | undefined) || error?.message || 'عملیات انجام نشد.';
};
const statusLabels: Record<string, string> = { open: 'باز', acknowledged: 'دیده‌شده', contacted: 'تماس‌گرفته‌شده', resolved: 'مختومه', referred: 'ارجاع‌شده' };
const actionLabels: Record<string, string> = { created: 'ایجاد پرونده', acknowledge: 'تأیید دریافت', contact: 'ثبت تماس', resolve: 'مختومه‌کردن', refer: 'ارجاع', reopen: 'بازگشایی', assign: 'تغییر مسئول', note: 'یادداشت' };

export default function RepeatedAbsencePolicy({ canManage, canView, canEraseSensitive, flash }: Props) {
  const [policy, setPolicy] = useState<Policy>(defaultPolicy);
  const [alerts, setAlerts] = useState<Row[]>([]);
  const [period, setPeriod] = useState<Row | null>(null);
  const [busy, setBusy] = useState(false);
  const [loadingAlerts, setLoadingAlerts] = useState(false);
  const [followups, setFollowups] = useState<Row[]>([]);
  const [assignableMembers, setAssignableMembers] = useState<Row[]>([]);
  const [followupFilter, setFollowupFilter] = useState('open');
  const [followupPage, setFollowupPage] = useState(1);
  const [followupLastPage, setFollowupLastPage] = useState(1);
  const [followupTotal, setFollowupTotal] = useState(0);
  const [loadingFollowups, setLoadingFollowups] = useState(false);
  const [savingFollowup, setSavingFollowup] = useState(false);
  const [newCaseFor, setNewCaseFor] = useState<Row | null>(null);
  const [newCaseNote, setNewCaseNote] = useState('');
  const [newCaseAssignee, setNewCaseAssignee] = useState('');
  const [activeCase, setActiveCase] = useState<Row | null>(null);
  const [caseAction, setCaseAction] = useState('acknowledge');
  const [caseAssignee, setCaseAssignee] = useState('');
  const [contactMethod, setContactMethod] = useState('phone');
  const [caseDetail, setCaseDetail] = useState('');
  const [historyOpen, setHistoryOpen] = useState<string | null>(null);
  const flashRef = useRef(flash);
  useEffect(() => { flashRef.current = flash; }, [flash]);

  useEffect(() => {
    if (!canManage) return;
    schoolApi.repeatedAbsencePolicy().then((result: any) => setPolicy({ ...defaultPolicy, ...(result?.policy || {}), escalation_rules: result?.policy?.escalation_rules || [] }))
      .catch(error => flashRef.current(errorText(error), 'error'));
  }, [canManage]);

  const loadAlerts = useCallback(async () => {
    setLoadingAlerts(true);
    try {
      const result: any = await schoolApi.repeatedAbsenceAlerts();
      setAlerts(result?.data || []);
      setPeriod(result?.period || null);
      if (!result?.policy_enabled) setPolicy(current => ({ ...current, enabled: false }));
    } catch (error) { flashRef.current(errorText(error), 'error'); }
    finally { setLoadingAlerts(false); }
  }, []);

  const loadFollowups = useCallback(async (status = followupFilter, page = 1) => {
    if (!canManage) return;
    setLoadingFollowups(true);
    try {
      const result: any = await schoolApi.repeatedAbsenceFollowups({ status, page });
      setFollowups(result?.data?.data || []);
      setFollowupPage(Number(result?.data?.current_page || page));
      setFollowupLastPage(Number(result?.data?.last_page || 1));
      setFollowupTotal(Number(result?.data?.total || 0));
      setAssignableMembers(result?.assignable_members || []);
    } catch (error) { flashRef.current(errorText(error), 'error'); }
    finally { setLoadingFollowups(false); }
  }, [canManage, followupFilter]);

  useEffect(() => { if (canView) void loadAlerts(); }, [canView, loadAlerts]);
  useEffect(() => { if (canManage) void loadFollowups(); }, [canManage, loadFollowups]);

  const save = async (event: FormEvent) => {
    event.preventDefault(); setBusy(true);
    try {
      const result: any = await schoolApi.saveRepeatedAbsencePolicy({ ...policy, threshold: Number(policy.threshold), lookback_days: Number(policy.lookback_days), late_weight: Number(policy.late_weight) });
      setPolicy({ ...defaultPolicy, ...(result?.policy || {}), escalation_rules: result?.policy?.escalation_rules || [] });
      flash('سیاست غیبت مکرر ذخیره شد.');
      await loadAlerts();
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setBusy(false); }
  };

  const createCase = async (event: FormEvent) => {
    event.preventDefault();
    if (!newCaseFor) return;
    setSavingFollowup(true);
    try {
      await schoolApi.createRepeatedAbsenceFollowup({ student_id: newCaseFor.student_id, assigned_to_membership_id: newCaseAssignee || null, context_note: newCaseNote.trim() || null });
      setNewCaseFor(null); setNewCaseNote(''); setNewCaseAssignee('');
      flash('پروندهٔ پیگیری ایجاد شد و در تاریخچه ثبت شد.');
      await loadFollowups();
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setSavingFollowup(false); }
  };

  const openAction = (item: Row, action: string) => {
    setActiveCase(item); setCaseAction(action); setCaseDetail(''); setContactMethod('phone');
    setCaseAssignee(item.assigned_to_membership_id || '');
  };

  const updateCase = async (event: FormEvent) => {
    event.preventDefault();
    if (!activeCase) return;
    setSavingFollowup(true);
    try {
      let data: Row = { action: caseAction };
      if (caseAction === 'contact') data = { ...data, contact_method: contactMethod, contact_result: caseDetail.trim() };
      if (caseAction === 'resolve' || caseAction === 'refer') data = { ...data, contact_result: caseDetail.trim() };
      if (caseAction === 'note') data = { ...data, context_note: caseDetail.trim() };
      if (caseAction === 'assign') data = { ...data, assigned_to_membership_id: caseAssignee || null };
      await schoolApi.updateRepeatedAbsenceFollowup(activeCase.id, data);
      setActiveCase(null); setCaseDetail('');
      flash('تغییر پرونده ثبت و ممیزی شد.');
      await loadFollowups();
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setSavingFollowup(false); }
  };

  const eraseFollowup = async (item: Row) => {
    if (!window.confirm('حذف دائمی پروندهٔ پیگیری و تاریخچهٔ اقدام‌های آن؟ این کار برگشت‌ناپذیر است و فقط دستی و audit‌شده انجام می‌شود. Legal hold فعال مانع حذف است.')) return;
    const reason = window.prompt('علت حذف (حداقل ۸ نویسه؛ جزئیات حساس را در متن علت ننویسید):');
    if (!reason?.trim() || reason.trim().length < 8) { if (reason !== null) flash('علت حذف باید دست‌کم ۸ نویسه باشد.', 'error'); return; }
    if (window.prompt('برای تأیید حذف، DELETE را دقیق وارد کنید:') !== 'DELETE') return;
    setSavingFollowup(true);
    try {
      const result: any = await schoolApi.eraseSensitiveFollowup(item.id, { reason: reason.trim(), confirmation: 'DELETE' });
      flash(`پرونده و تاریخچهٔ آن حذف و ممیزی شد؛ اقدام‌های حذف‌شده: ${result?.dependent_actions_removed ?? 0}.`);
      await loadFollowups();
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setSavingFollowup(false); }
  };

  if (!canManage && !canView) return null;
  return <>
    <section className="card">
      <div className="card-head"><div><h2>سیاست غیبت مکرر</h2><p>آستانه، بازهٔ بررسی و نحوهٔ شمارش را مدرسه تنظیم می‌کند؛ رسیدن به آستانه صرفاً نیاز به بررسی انسانی ایجاد می‌کند و خودکار باعث اقدام انضباطی یا محدودیت نمی‌شود.</p></div></div>
      {canManage && <form className="form-stack" onSubmit={save}>
        <label className="check-line"><input type="checkbox" checked={Boolean(policy.enabled)} onChange={event => setPolicy({ ...policy, enabled: event.target.checked })}/> فعال‌سازی محاسبهٔ هشدار</label>
        <div className="form-grid">
          <label className="field"><span>پنجرهٔ بررسی (روز)</span><input className="input" type="number" min="1" max="365" required value={policy.lookback_days} onChange={event => setPolicy({ ...policy, lookback_days: Number(event.target.value) })}/></label>
          <label className="field"><span>نوع آستانه</span><select className="input" value={policy.threshold_mode} onChange={event => setPolicy({ ...policy, threshold_mode: event.target.value as Policy['threshold_mode'] })}><option value="count">تعداد/امتیاز وزنی</option><option value="percentage">درصد از فرصت‌های حضور ثبت‌شده</option></select></label>
          {policy.threshold_mode === 'percentage' ? <label className="field"><span>حدنصاب درصدی (۰ تا ۱۰۰)</span><input className="input" type="number" min="0.01" max="100" step="0.01" required value={policy.percentage_threshold ?? ''} onChange={event => setPolicy({ ...policy, percentage_threshold: event.target.value === '' ? null : Number(event.target.value) })}/></label> : <label className="field"><span>آستانهٔ تعداد/امتیاز</span><input className="input" type="number" min="1" max="1000" required value={policy.threshold} onChange={event => setPolicy({ ...policy, threshold: Number(event.target.value) })}/></label>}
          <label className="field"><span>واحد شمارش</span><select className="input" value={policy.measurement_unit} onChange={event => setPolicy({ ...policy, measurement_unit: event.target.value as Policy['measurement_unit'] })}><option value="days">روزهای متمایز</option><option value="sessions">جلسه‌های ثبت‌شده</option></select></label>
          <label className="field"><span>دامنهٔ تاریخچه</span><select className="input" value={policy.scope_mode} onChange={event => setPolicy({ ...policy, scope_mode: event.target.value as Policy['scope_mode'] })}><option value="classroom">هر کلاس جداگانه</option><option value="grade">کل پایه در همان سال تحصیلی</option><option value="student">همهٔ کلاس‌های دانش‌آموز</option></select></label>
          <label className="field"><span>وزن تأخیر (۰ تا ۱)</span><input className="input" type="number" min="0" max="1" step="0.25" value={policy.late_weight} disabled={!policy.count_late} onChange={event => setPolicy({ ...policy, late_weight: Number(event.target.value) })}/></label>
          <label className="field"><span>اقدام پس از رسیدن به آستانه</span><select className="input" value={policy.follow_up_action} onChange={event => setPolicy({ ...policy, follow_up_action: event.target.value as Policy['follow_up_action'] })}><option value="report_only">فقط ثبت هشدار</option><option value="notify_guardian">اعلان به سرپرست</option><option value="notify_school_manager">اعلان به مدیران مدرسه</option><option value="notify_both">اعلان به سرپرست و مدیران</option></select></label>
          <label className="field"><span>مهلت تکرار اعلان (روز)</span><input className="input" type="number" min="0" max="90" required value={policy.cooldown_days} disabled={policy.follow_up_action === 'report_only'} onChange={event => setPolicy({ ...policy, cooldown_days: Number(event.target.value) })}/></label>
        </div>
        <div className="choice-box"><label><input type="checkbox" checked={policy.count_late} onChange={event => setPolicy({ ...policy, count_late: event.target.checked })}/> تأخیر در امتیاز تکرار لحاظ شود</label><label><input type="checkbox" checked={policy.count_excused} onChange={event => setPolicy({ ...policy, count_excused: event.target.checked })}/> غیبت موجه لحاظ شود</label></div>
        <div className="form-stack"><div className="card-head"><div><h3>سطوح تشدید اختیاری</h3><p>در هر سطح می‌توان اقدام اطلاع‌رسانی جدا تعیین کرد؛ خالی‌گذاشتن فهرست یعنی فقط اقدام پایه.</p></div><button type="button" className="btn btn-secondary" disabled={policy.escalation_rules.length >= 5} onClick={() => { const base = policy.threshold_mode === 'percentage' ? Number(policy.percentage_threshold || 0) : Number(policy.threshold); const previous = policy.escalation_rules[policy.escalation_rules.length - 1]?.minimum_value ?? base; setPolicy({ ...policy, escalation_rules: [...policy.escalation_rules, { minimum_value: Math.min(policy.threshold_mode === 'percentage' ? 100 : 1000, Number(previous) + (policy.threshold_mode === 'percentage' ? 5 : 1)), action: 'notify_school_manager' }] }); }}>افزودن سطح</button></div>{policy.escalation_rules.map((rule, index) => <div className="form-grid" key={index}><label className="field"><span>سطح {fa(index + 1)} · حداقل {policy.threshold_mode === 'percentage' ? 'درصد' : 'امتیاز'}</span><input className="input" type="number" min="0.01" max={policy.threshold_mode === 'percentage' ? 100 : 1000} step={policy.threshold_mode === 'percentage' ? 0.01 : 1} value={rule.minimum_value} onChange={event => setPolicy({ ...policy, escalation_rules: policy.escalation_rules.map((item, i) => i === index ? { ...item, minimum_value: Number(event.target.value) } : item) })}/></label><label className="field"><span>اقدام این سطح</span><select className="input" value={rule.action} onChange={event => setPolicy({ ...policy, escalation_rules: policy.escalation_rules.map((item, i) => i === index ? { ...item, action: event.target.value as typeof item.action } : item) })}><option value="report_only">فقط ثبت هشدار</option><option value="notify_guardian">اعلان به سرپرست</option><option value="notify_school_manager">اعلان به مدیران مدرسه</option><option value="notify_both">اعلان به سرپرست و مدیران</option></select></label><button type="button" className="btn btn-quiet" onClick={() => setPolicy({ ...policy, escalation_rules: policy.escalation_rules.filter((_, i) => i !== index) })}>حذف سطح</button></div>)}</div>
        <div className="form-note">مخرج درصد، تعداد روزهای متمایز یا جلسه‌هایی است که برای همان دانش‌آموز در همان کلاس، حضور و غیاب نهایی ثبت شده است؛ روز/جلسهٔ فاقد ثبت وارد مخرج نمی‌شود. آستانهٔ درصد و سطوح تشدید مستقل از هم تنظیم می‌شوند. تأخیر با وزن تنظیمی و غیبت موجه فقط در صورت انتخاب لحاظ می‌شود. پیش‌نویس‌ها وارد محاسبه نمی‌شوند. هشدار هیچ اقدام انضباطی یا محدودیتی به‌صورت خودکار اجرا نمی‌کند.</div>
        <div className="inline-actions"><button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'در حال ذخیره…' : 'ذخیرهٔ سیاست'}</button><button className="btn btn-secondary" type="button" disabled={loadingAlerts} onClick={() => void loadAlerts()}>{loadingAlerts ? 'در حال محاسبه…' : 'به‌روزرسانی پیش‌نمایش'}</button></div>
      </form>}
      {!canManage && <div className="inline-actions"><button className="btn btn-secondary" type="button" disabled={loadingAlerts} onClick={() => void loadAlerts()}>{loadingAlerts ? 'در حال محاسبه…' : 'به‌روزرسانی پیش‌نمایش'}</button></div>}
      {period && <p className="form-note">بازهٔ محاسبه: {period.from} تا {period.to} · {period.measurement_unit === 'days' ? 'روزهای متمایز' : 'جلسه‌ها'} · آستانه: {fa(policy.threshold_mode === 'percentage' ? policy.percentage_threshold : policy.threshold)}{policy.threshold_mode === 'percentage' ? '٪' : ''}</p>}
      {loadingAlerts ? <div className="loading"><span className="spinner"/>در حال محاسبهٔ هشدارها…</div> : alerts.length ? <div className="table-wrap"><table><thead><tr><th>دانش‌آموز</th><th>شماره</th><th>{policy.scope_mode === 'grade' ? 'پایه / سال' : policy.scope_mode === 'student' ? 'دامنه' : 'کلاس'}</th><th>غیبت</th><th>تأخیر</th><th>موجه</th><th>امتیاز</th><th>درصد</th><th>آستانهٔ اعمال‌شده</th>{canManage&&<th>پیگیری انسانی</th>}</tr></thead><tbody>{alerts.map((row: Row) => <tr key={`${row.classroom_id}-${row.student_id}`}><td><b>{row.student_name}</b></td><td>{row.student_number || '—'}</td><td>{row.classroom}</td><td>{fa(row.absent_count)}</td><td>{fa(row.late_count)}</td><td>{fa(row.excused_count)}</td><td>{fa(row.weighted_total)}</td><td>{fa(row.percentage_total)}٪ ({fa(row.opportunities)} فرصت)</td><td>{fa(row.metric_value)} / {fa(row.threshold)}{row.escalation_level ? ` · سطح ${fa(row.escalation_level)}` : ''}</td>{canManage&&<td><button className="btn btn-secondary" type="button" onClick={() => setNewCaseFor(row)}>ایجاد پروندهٔ پیگیری</button></td>}</tr>)}</tbody></table></div> : <div className="empty"><span>✓</span><p>{policy.enabled ? 'برای بازه و آستانهٔ فعلی هشداری پیدا نشد.' : 'سیاست غیرفعال است؛ برای محاسبه، آن را فعال و ذخیره کنید.'}</p></div>}
    </section>

    {canManage && <section className="card">
      <div className="card-head"><div><h2>پرونده‌های پیگیری</h2><p>تخصیص مسئول، ثبت تماس و نتیجه، ارجاع یا بستن پرونده با سابقهٔ ممیزی غیرقابل‌حذف.</p></div><label className="field"><span>وضعیت</span><select className="input" value={followupFilter} onChange={event => setFollowupFilter(event.target.value)}><option value="open">باز</option><option value="acknowledged">دیده‌شده</option><option value="contacted">تماس‌گرفته‌شده</option><option value="resolved">مختومه</option><option value="referred">ارجاع‌شده</option><option value="all">همه</option></select></label></div>
      {loadingFollowups ? <div className="loading"><span className="spinner"/>در حال بارگذاری پرونده‌ها…</div> : followups.length ? <div className="item-list">{followups.map((item: Row) => {
        const isOpen = historyOpen === item.id;
        const terminal = ['resolved', 'referred'].includes(item.status);
        return <article className="list-item" key={item.id}><div className="item-icon violet">◷</div><div className="item-main"><div className="item-title"><b>{item.student ? `${item.student.first_name} ${item.student.last_name}` : 'دانش‌آموز حذف‌شده'}</b><span className={`status ${terminal ? 'status-active' : 'status-draft'}`}>{statusLabels[item.status] || item.status}</span></div><p>مسئول: {item.assigned_membership?.user?.name || 'تعیین‌نشده'} · ایجادکننده: {item.creator?.name || '—'} · آخرین تغییر: {item.updated_at ? formatDateTime24(item.updated_at) : '—'}</p><div className="meta">شناسهٔ پرونده برای Legal hold: {item.id}</div>{item.contact_method && <p>روش آخرین تماس: {item.contact_method === 'phone' ? 'تلفنی' : item.contact_method === 'in_person' ? 'حضوری' : item.contact_method === 'portal' ? 'درگاه مدرسه' : 'سایر'}</p>}{item.context_note && <p className="form-note">یادداشت رمزگذاری‌شده: {item.context_note}</p>}
          <div className="inline-actions"><button className="btn btn-quiet" type="button" onClick={() => setHistoryOpen(isOpen ? null : item.id)}>{isOpen ? 'بستن تاریخچه' : 'مشاهدهٔ تاریخچه'}</button>{!terminal && <><button className="btn btn-secondary" type="button" onClick={() => openAction(item, 'acknowledge')}>تأیید دریافت</button><button className="btn btn-secondary" type="button" onClick={() => openAction(item, 'contact')}>ثبت تماس</button><button className="btn btn-secondary" type="button" onClick={() => openAction(item, 'assign')}>تغییر مسئول</button><button className="btn btn-quiet" type="button" onClick={() => openAction(item, 'note')}>یادداشت</button><button className="btn btn-primary" type="button" onClick={() => openAction(item, 'resolve')}>بستن پرونده</button><button className="btn btn-secondary" type="button" onClick={() => openAction(item, 'refer')}>ارجاع</button></>}{terminal&&<button className="btn btn-secondary" type="button" onClick={() => openAction(item, 'reopen')}>بازگشایی</button>}{canEraseSensitive&&<button className="btn btn-danger" type="button" disabled={savingFollowup} onClick={() => void eraseFollowup(item)}>حذف دستی پرونده</button>}</div>
          {isOpen && <div className="form-note"><b>تاریخچهٔ اقدام‌ها</b>{item.actions?.length ? <ol>{[...item.actions].reverse().map((action: Row) => <li key={action.id}>{actionLabels[action.action_key] || action.action_key} · {action.actor?.name || 'کاربر حذف‌شده'} · {action.created_at ? formatDateTime24(action.created_at) : '—'}{action.to_status ? ` · ${statusLabels[action.to_status] || action.to_status}` : ''}{action.encrypted_detail ? <div>{action.encrypted_detail}</div> : null}</li>)}</ol> : <p>تاریخچه‌ای وجود ندارد.</p>}</div>}
        </div></article>;
      })}</div> : <div className="empty"><span>✓</span><p>پرونده‌ای با این وضعیت وجود ندارد.</p></div>}
      {followupLastPage > 1 && <div className="pagination"><span>مورد {fa(followupTotal)} · صفحهٔ {fa(followupPage)} از {fa(followupLastPage)}</span><div><button className="btn btn-secondary" type="button" disabled={loadingFollowups || followupPage <= 1} onClick={() => void loadFollowups(followupFilter, followupPage - 1)}>قبلی</button><button className="btn btn-secondary" type="button" disabled={loadingFollowups || followupPage >= followupLastPage} onClick={() => void loadFollowups(followupFilter, followupPage + 1)}>بعدی</button></div></div>}
    </section>}

    {newCaseFor && <div className="modal-backdrop"><section className="modal" role="dialog" aria-modal="true" aria-labelledby="new-followup-title"><header className="card-head"><div><h2 id="new-followup-title">ایجاد پروندهٔ پیگیری</h2><p>{newCaseFor.student_name} · {newCaseFor.classroom}</p></div></header><form className="form-stack" onSubmit={createCase}><label className="field"><span>مسئول پیگیری</span><select className="input" value={newCaseAssignee} onChange={event => setNewCaseAssignee(event.target.value)}><option value="">تعیین‌نشده</option>{assignableMembers.map((member: Row) => <option key={member.id} value={member.id}>{member.name} · {member.role_key}{member.email ? ` · ${member.email}` : ''}</option>)}</select></label><label className="field"><span>یادداشت اولیهٔ داخلی (رمزگذاری‌شده)</span><textarea className="input" rows={3} maxLength={2000} value={newCaseNote} onChange={event => setNewCaseNote(event.target.value)} placeholder="فقط اطلاعات ضروری پیگیری؛ از درج جزئیات سلامت خودداری کنید."/></label><div className="inline-actions"><button className="btn btn-primary" disabled={savingFollowup}>{savingFollowup ? 'در حال ثبت…' : 'ایجاد پرونده'}</button><button className="btn btn-secondary" type="button" disabled={savingFollowup} onClick={() => setNewCaseFor(null)}>انصراف</button></div></form></section></div>}

    {activeCase && <div className="modal-backdrop"><section className="modal" role="dialog" aria-modal="true" aria-labelledby="followup-action-title"><header className="card-head"><div><h2 id="followup-action-title">{actionLabels[caseAction] || 'اقدام روی پرونده'}</h2><p>{activeCase.student ? `${activeCase.student.first_name} ${activeCase.student.last_name}` : 'پروندهٔ پیگیری'}</p></div></header><form className="form-stack" onSubmit={updateCase}>
      {caseAction === 'assign' && <label className="field"><span>مسئول</span><select className="input" value={caseAssignee} onChange={event => setCaseAssignee(event.target.value)}><option value="">بدون مسئول</option>{assignableMembers.map((member: Row) => <option key={member.id} value={member.id}>{member.name} · {member.role_key}</option>)}</select></label>}
      {caseAction === 'contact' && <label className="field"><span>روش تماس</span><select className="input" value={contactMethod} onChange={event => setContactMethod(event.target.value)}><option value="phone">تلفنی</option><option value="in_person">حضوری</option><option value="portal">درگاه مدرسه</option><option value="other">سایر</option></select></label>}
      {['contact', 'resolve', 'refer'].includes(caseAction) && <label className="field"><span>{caseAction === 'contact' ? 'نتیجهٔ تماس' : 'نتیجه / مقصد پیگیری'} (رمزگذاری‌شده)</span><textarea className="input" rows={4} maxLength={2000} required value={caseDetail} onChange={event => setCaseDetail(event.target.value)} placeholder="خلاصهٔ حداقلی و غیرپزشکی؛ از ثبت دادهٔ سلامت خودداری کنید."/></label>}
      {caseAction === 'note' && <label className="field"><span>یادداشت داخلی (رمزگذاری‌شده)</span><textarea className="input" rows={4} maxLength={2000} required value={caseDetail} onChange={event => setCaseDetail(event.target.value)}/></label>}
      {caseAction === 'acknowledge' && <p className="form-note">تأیید دریافت به نام حساب فعلی و زمان اقدام ثبت می‌شود.</p>}
      {caseAction === 'reopen' && <p className="form-note">بازگشایی پروندهٔ مختومه یا ارجاع‌شده به‌عنوان رخداد تازه در تاریخچه ثبت خواهد شد.</p>}
      <div className="inline-actions"><button className="btn btn-primary" disabled={savingFollowup}>{savingFollowup ? 'در حال ثبت…' : 'ثبت اقدام'}</button><button className="btn btn-secondary" type="button" disabled={savingFollowup} onClick={() => setActiveCase(null)}>انصراف</button></div>
    </form></section></div>}
  </>;
}
