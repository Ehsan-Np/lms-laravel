import { type FormEvent, useEffect, useRef, useState } from 'react';
import { schoolApi } from './api';

type Row = Record<string, any>;
type Props = { role: string; canManage: boolean; canOperate: boolean; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
const fa = (value: any) => value == null ? '—' : new Intl.NumberFormat('fa-IR').format(Number(value));
const today = () => { const now = new Date(); return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };
const blankStop = (sequence: number) => ({ stop_name: '', sequence, planned_time: '' });

export default function Transport({ role, canManage, canOperate, flash }: Props) {
  const ownRole = ['student', 'guardian'].includes(role);
  const [routes, setRoutes] = useState<Row[]>([]);
  const [mine, setMine] = useState<Row[]>([]);
  const [selectedRouteId, setSelectedRouteId] = useState('');
  const [assignments, setAssignments] = useState<Row[]>([]);
  const [roster, setRoster] = useState<Row[]>([]);
  const [serviceDate, setServiceDate] = useState(today());
  const [vehicleForm, setVehicleForm] = useState({ label: '', registration_number: '', capacity: '' });
  const [routeForm, setRouteForm] = useState<any>({ route_name: '', direction: 'to_school', vehicle_id: '', driver_user_id: '', stops: [blankStop(1), blankStop(2)] });
  const [studentQuery, setStudentQuery] = useState('');
  const [students, setStudents] = useState<Row[]>([]);
  const [selectedStudent, setSelectedStudent] = useState<Row | null>(null);
  const [assignmentForm, setAssignmentForm] = useState({ stop_id: '', starts_on: today(), ends_on: '' });
  const [drivers, setDrivers] = useState<Row[]>([]);
  const [driverQuery, setDriverQuery] = useState('');
  const [selectedDriver, setSelectedDriver] = useState<Row | null>(null);
  const [vehicles, setVehicles] = useState<Row[]>([]);
  const [statusDrafts, setStatusDrafts] = useState<Record<string, string>>({});
  const [loading, setLoading] = useState(false);
  const [working, setWorking] = useState(false);
  const flashRef = useRef(flash);
  useEffect(() => { flashRef.current = flash; }, [flash]);

  const loadRoutes = async () => {
    if (ownRole || !canOperate) return;
    setLoading(true);
    try {
      const result: any = await schoolApi.transportRoutes();
      const items = result?.data || [];
      setRoutes(items);
      setSelectedRouteId(current => items.some((item: Row) => item.id === current) ? current : items[0]?.id || '');
    } catch (error: any) { flashRef.current(error?.message || 'بارگذاری مسیرها ناموفق بود.', 'error'); }
    finally { setLoading(false); }
  };

  useEffect(() => {
    if (!ownRole && canManage) schoolApi.transportVehicleList().then((result: any) => setVehicles(result?.data || []))
      .catch((error: any) => flashRef.current(error?.message || 'بارگذاری وسایل نقلیه ناموفق بود.', 'error'));
  }, [ownRole, canManage]);

  useEffect(() => {
    if (ownRole) {
      setLoading(true);
      schoolApi.transportMyAssignments(today()).then((result: any) => setMine(result?.data || []))
        .catch((error: any) => flashRef.current(error?.message || 'بارگذاری سرویس‌های تخصیص‌یافته ناموفق بود.', 'error'))
        .finally(() => setLoading(false));
      return;
    }
    void loadRoutes();
  }, [ownRole, canOperate]);

  useEffect(() => {
    if (ownRole || !canManage || !selectedRouteId) { setAssignments([]); return; }
    schoolApi.transportAssignments(selectedRouteId, 'active').then((result: any) => setAssignments(result?.data || []))
      .catch((error: any) => flashRef.current(error?.message || 'بارگذاری تخصیص‌ها ناموفق بود.', 'error'));
  }, [ownRole, canManage, selectedRouteId]);

  useEffect(() => {
    if (ownRole || !canOperate || !selectedRouteId || serviceDate > today()) { setRoster([]); return; }
    let live = true;
    schoolApi.transportRoster(selectedRouteId, serviceDate).then((result: any) => {
      if (live) {
        const rows = result?.data || [];
        setRoster(rows);
        setStatusDrafts(Object.fromEntries(rows.map((row: Row) => [row.id, row.roster_status || ''])));
      }
    }).catch((error: any) => { if (live) flashRef.current(error?.message || 'بارگذاری فهرست روزانه ناموفق بود.', 'error'); });
    return () => { live = false; };
  }, [ownRole, canOperate, selectedRouteId, serviceDate]);

  useEffect(() => {
    if (!canManage || driverQuery.trim().length < 2) { setDrivers([]); return; }
    let live = true;
    const timer = window.setTimeout(() => {
      schoolApi.transportDriverOptions(driverQuery.trim()).then((result: any) => { if (live) setDrivers(result?.data || []); })
        .catch((error: any) => { if (live) flashRef.current(error?.message || 'جست‌وجوی راننده ناموفق بود.', 'error'); });
    }, 250);
    return () => { live = false; window.clearTimeout(timer); };
  }, [canManage, driverQuery]);

  useEffect(() => {
    if (!canManage || studentQuery.trim().length < 2) { setStudents([]); return; }
    let live = true;
    const timer = window.setTimeout(() => {
      schoolApi.transportStudentOptions(studentQuery.trim()).then((result: any) => { if (live) setStudents(result?.data || []); })
        .catch((error: any) => { if (live) flashRef.current(error?.message || 'جست‌وجوی دانش‌آموز ناموفق بود.', 'error'); });
    }, 250);
    return () => { live = false; window.clearTimeout(timer); };
  }, [canManage, studentQuery]);

  const selectedRoute = routes.find(route => route.id === selectedRouteId);

  const createVehicle = async (event: FormEvent) => {
    event.preventDefault();
    setWorking(true);
    try {
      const result: any = await schoolApi.transportVehicles({ ...vehicleForm, capacity: vehicleForm.capacity ? Number(vehicleForm.capacity) : null });
      setVehicles(current => [...current, result.vehicle]);
      setVehicleForm({ label: '', registration_number: '', capacity: '' });
      flash('وسیلهٔ نقلیه ثبت شد؛ برای مسیر قابل انتخاب است.');
    } catch (error: any) { flash(error?.message || 'ثبت وسیله ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const createRoute = async (event: FormEvent) => {
    event.preventDefault();
    const stops = routeForm.stops.filter((stop: Row) => stop.stop_name.trim()).map((stop: Row, index: number) => ({ ...stop, sequence: index + 1, planned_time: stop.planned_time || null }));
    if (!stops.length) { flash('حداقل یک ایستگاه لازم است.', 'error'); return; }
    setWorking(true);
    try {
      const result: any = await schoolApi.transportCreateRoute({ ...routeForm, vehicle_id: routeForm.vehicle_id || null, driver_user_id: selectedDriver?.id || null, stops });
      flash('مسیر و ایستگاه‌ها ثبت شدند.');
      setRouteForm({ route_name: '', direction: 'to_school', vehicle_id: '', driver_user_id: '', stops: [blankStop(1), blankStop(2)] });
      setDriverQuery(''); setSelectedDriver(null);
      await loadRoutes();
      setSelectedRouteId(result.route.id);
    } catch (error: any) { flash(error?.message || 'ثبت مسیر ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const assign = async (event: FormEvent) => {
    event.preventDefault();
    if (!selectedRoute || !selectedStudent || !assignmentForm.stop_id) { flash('مسیر، ایستگاه و دانش‌آموز را انتخاب کنید.', 'error'); return; }
    setWorking(true);
    try {
      await schoolApi.transportAssignStudent({ route_id: selectedRoute.id, stop_id: assignmentForm.stop_id, student_id: selectedStudent.id, starts_on: assignmentForm.starts_on || null, ends_on: assignmentForm.ends_on || null });
      flash('دانش‌آموز به مسیر تخصیص یافت.');
      setSelectedStudent(null); setStudentQuery(''); setAssignmentForm(current => ({ ...current, stop_id: '', ends_on: '' }));
      await loadRoutes();
      const result: any = await schoolApi.transportAssignments(selectedRoute.id, 'active');
      setAssignments(result?.data || []);
    } catch (error: any) { flash(error?.message || 'تخصیص دانش‌آموز ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const recordStatus = async (assignment: Row) => {
    const status = statusDrafts[assignment.id];
    if (!status) { flash('وضعیت فهرست را انتخاب کنید.', 'error'); return; }
    setWorking(true);
    try {
      await schoolApi.transportRecordRoster(assignment.id, serviceDate, status);
      flash('وضعیت فهرست مسیر ثبت شد.');
      const result: any = await schoolApi.transportRoster(selectedRouteId, serviceDate);
      const rows = result?.data || [];
      setRoster(rows);
      setStatusDrafts(Object.fromEntries(rows.map((row: Row) => [row.id, row.roster_status || ''])));
    } catch (error: any) { flash(error?.message || 'ثبت وضعیت فهرست ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const cancelAssignment = async (assignment: Row) => {
    setWorking(true);
    try {
      await schoolApi.transportCancelAssignment(assignment.id);
      flash('تخصیص مسیر لغو شد.');
      const result: any = await schoolApi.transportAssignments(selectedRouteId, 'active');
      setAssignments(result?.data || []);
      await loadRoutes();
    } catch (error: any) { flash(error?.message || 'لغو تخصیص ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  if (ownRole) return <section className="card"><div className="card-head"><div><h2>مسیر و ایستگاه‌های دانش‌آموز</h2><p>فقط تخصیص‌های فعال و مرتبط با حساب شما نمایش داده می‌شوند؛ مکان‌یابی زنده در این نسخه وجود ندارد.</p></div></div>{loading ? <div className="loading"><span className="spinner"/>در حال دریافت اطلاعات</div> : mine.length ? <div className="item-list">{mine.map((item, index) => <article className="list-item" key={`${item.student?.id}-${item.route?.name}-${index}`}><div className="item-icon blue">⇆</div><div className="item-main"><div className="item-title"><b>{item.student?.name}</b><span className="status status-active">{item.route?.direction === 'to_school' ? 'به مدرسه' : 'از مدرسه'}</span></div><p>مسیر: {item.route?.name || '—'} · ایستگاه {fa(item.stop?.sequence)}: {item.stop?.name || '—'} · ساعت {item.stop?.planned_time || '—'}</p><div className="meta">وضعیت امروز: {thisStatus(item.status)}</div></div></article>)}</div> : <div className="empty">برای امروز مسیر فعالی به این حساب تخصیص داده نشده است.</div>}</section>;

  return <>
    {canManage && <section className="settings-grid">
      <form className="card form-stack" onSubmit={createVehicle}><div className="card-head"><div><h2>وسیلهٔ نقلیه</h2><p>ظرفیت برای جلوگیری از تخصیص بیش از حد استفاده می‌شود.</p></div></div><label className="field"><span>نام نمایشی</span><input className="input" maxLength={100} required value={vehicleForm.label} onChange={event => setVehicleForm(current => ({ ...current, label: event.target.value }))}/></label><label className="field"><span>شمارهٔ شناسه/پلاک</span><input className="input" maxLength={32} required value={vehicleForm.registration_number} onChange={event => setVehicleForm(current => ({ ...current, registration_number: event.target.value }))}/></label><label className="field"><span>ظرفیت نفر</span><input className="input" type="number" min="1" max="300" value={vehicleForm.capacity} onChange={event => setVehicleForm(current => ({ ...current, capacity: event.target.value }))}/></label><button className="btn btn-secondary" type="submit" disabled={working}>ثبت وسیله</button></form>
      <form className="card form-stack" onSubmit={createRoute}><div className="card-head"><div><h2>ساخت مسیر و ایستگاه‌ها</h2><p>نشانی منزل یا GPS در این فرم ثبت نمی‌شود.</p></div></div><label className="field"><span>نام مسیر</span><input className="input" maxLength={120} required value={routeForm.route_name} onChange={event => setRouteForm((current: Row) => ({ ...current, route_name: event.target.value }))}/></label><div className="form-grid"><label className="field"><span>جهت</span><select className="input" value={routeForm.direction} onChange={event => setRouteForm((current: Row) => ({ ...current, direction: event.target.value }))}><option value="to_school">به مدرسه</option><option value="from_school">از مدرسه</option></select></label><label className="field"><span>وسیله</span><select className="input" value={routeForm.vehicle_id} onChange={event => setRouteForm((current: Row) => ({ ...current, vehicle_id: event.target.value }))}><option value="">بدون وسیلهٔ متصل</option>{vehicles.map(vehicle => <option key={vehicle.id} value={vehicle.id}>{vehicle.label} · {vehicle.registration_number}</option>)}</select></label></div><label className="field"><span>راننده (معلم/کارمند)</span><input className="input" value={driverQuery} onChange={event => { setDriverQuery(event.target.value); setSelectedDriver(null); }} placeholder="جست‌وجوی نام راننده" /></label>{drivers.length > 0 && <div className="item-list">{drivers.map(driver => <button key={driver.id} type="button" className="conversation-option" onClick={() => { setSelectedDriver(driver); setDriverQuery(driver.name); setDrivers([]); }}><span className="avatar">♙</span><span><b>{driver.name}</b></span></button>)}</div>}{selectedDriver && <p className="form-note">رانندهٔ مسیر: {selectedDriver.name}</p>}{routeForm.stops.map((stop: Row, index: number) => <div className="form-grid" key={index}><label className="field"><span>ایستگاه {fa(index + 1)}</span><input className="input" maxLength={120} required={index < 1} value={stop.stop_name} onChange={event => setRouteForm((current: Row) => ({ ...current, stops: current.stops.map((item: Row, itemIndex: number) => itemIndex === index ? { ...item, stop_name: event.target.value } : item) }))}/></label><label className="field"><span>زمان تقریبی</span><input className="input" type="text" dir="ltr" placeholder="HH:MM" pattern="(?:[01]\d|2[0-3]):[0-5]\d" title="قالب ۲۴ساعته، مانند 08:30" value={stop.planned_time} onChange={event => setRouteForm((current: Row) => ({ ...current, stops: current.stops.map((item: Row, itemIndex: number) => itemIndex === index ? { ...item, planned_time: event.target.value } : item) }))}/></label></div>)}<div className="inline-actions"><button className="btn btn-quiet" type="button" disabled={routeForm.stops.length >= 30} onClick={() => setRouteForm((current: Row) => ({ ...current, stops: [...current.stops, blankStop(current.stops.length + 1)] }))}>＋ ایستگاه</button><button className="btn btn-primary" type="submit" disabled={working}>{working ? 'در حال ثبت…' : 'ثبت مسیر'}</button></div></form>
    </section>}

    <section className="card"><div className="card-head"><div><h2>{canManage ? 'مسیرهای سرویس' : 'مسیرهای مجاز برای این حساب'}</h2><p>جهت، ایستگاه، راننده و ظرفیت فقط در محدودهٔ مدرسهٔ فعال بررسی می‌شوند.</p></div><button className="btn btn-secondary" onClick={() => void loadRoutes()} disabled={loading}>بارگذاری مجدد</button></div>{loading ? <div className="loading"><span className="spinner"/>در حال دریافت مسیرها</div> : routes.length ? <div className="item-list">{routes.map(route => <article className="list-item" key={route.id}><div className="item-icon blue">⇆</div><div className="item-main"><div className="item-title"><b>{route.route_name}</b><span className="status status-active">{route.direction === 'to_school' ? 'به مدرسه' : 'از مدرسه'}</span></div><p>راننده: {route.driver?.name || 'تخصیص‌نیافته'} · وسیله: {route.vehicle?.label || '—'}{route.vehicle?.registration_number ? ` · ${route.vehicle.registration_number}` : ''} · تخصیص فعال: {fa(route.active_assignments_count ?? 0)}</p><div className="meta">{(route.stops || []).map((stop: Row) => `${fa(stop.sequence)}. ${stop.stop_name}${stop.planned_time ? ` (${stop.planned_time.slice(0,5)})` : ''}`).join(' · ') || 'بدون ایستگاه'}</div></div><div className="inline-actions"><button className="btn btn-secondary" onClick={() => setSelectedRouteId(route.id)}>فهرست روزانه</button>{canManage && <button className="btn btn-quiet" onClick={() => setSelectedRouteId(route.id)}>تخصیص دانش‌آموز</button>}</div></article>)}</div> : <div className="empty">مسیر مجازی برای نمایش وجود ندارد.</div>}</section>

    {canOperate && selectedRoute && <section className="card"><div className="card-head"><div><h2>فهرست «{selectedRoute.route_name}»</h2><p>ثبت وضعیت دستی است و موقعیت زنده جمع‌آوری نمی‌شود.</p></div><label className="field"><span>تاریخ سرویس</span><input className="input" type="date" max={today()} value={serviceDate} onChange={event => setServiceDate(event.target.value)}/></label></div>
      {canManage && <form className="form-grid" onSubmit={assign}><label className="field"><span>ایستگاه</span><select className="input" required value={assignmentForm.stop_id} onChange={event => setAssignmentForm(current => ({ ...current, stop_id: event.target.value }))}><option value="">انتخاب ایستگاه</option>{(selectedRoute.stops || []).filter((stop: Row) => stop.status === 'active').map((stop: Row) => <option key={stop.id} value={stop.id}>{fa(stop.sequence)} · {stop.stop_name}</option>)}</select></label><label className="field"><span>جست‌وجوی دانش‌آموز</span><input className="input" minLength={2} value={studentQuery} onChange={event => { setStudentQuery(event.target.value); setSelectedStudent(null); }} placeholder="نام یا شمارهٔ دانش‌آموزی" /></label>{students.length > 0 && <div className="item-list">{students.map(student => <button type="button" className="conversation-option" key={student.id} onClick={() => { setSelectedStudent(student); setStudentQuery(`${student.name} · ${student.student_number || ''}`); setStudents([]); }}><span className="avatar">♙</span><span><b>{student.name}</b><small>{student.student_number || '—'} · {student.grade || '—'}</small></span></button>)}</div>}{selectedStudent && <p className="form-note">دانش‌آموز: {selectedStudent.name}</p>}<label className="field"><span>شروع تخصیص</span><input className="input" type="date" value={assignmentForm.starts_on} onChange={event => setAssignmentForm(current => ({ ...current, starts_on: event.target.value }))}/></label><label className="field"><span>پایان تخصیص (اختیاری)</span><input className="input" type="date" min={assignmentForm.starts_on} value={assignmentForm.ends_on} onChange={event => setAssignmentForm(current => ({ ...current, ends_on: event.target.value }))}/></label><button className="btn btn-primary" type="submit" disabled={working || !selectedStudent || !assignmentForm.stop_id}>تخصیص دانش‌آموز</button></form>}
      {canManage && assignments.length > 0 && <div className="table-wrap" style={{marginTop:14}}><table><thead><tr><th>دانش‌آموز</th><th>ایستگاه</th><th>بازه</th><th>عملیات</th></tr></thead><tbody>{assignments.map(item => <tr key={item.id}><td>{item.student?.name} · {item.student?.student_number}</td><td>{item.stop?.stop_name}</td><td>{item.starts_on} تا {item.ends_on || 'پایان‌نیافته'}</td><td><button className="btn btn-danger" disabled={working} onClick={() => void cancelAssignment(item)}>لغو تخصیص</button></td></tr>)}</tbody></table></div>}
      {loading ? <div className="loading"><span className="spinner"/>در حال دریافت فهرست روزانه</div> : roster.length ? <div className="table-wrap" style={{marginTop:14}}><table><thead><tr><th>دانش‌آموز</th><th>شماره</th><th>ایستگاه</th><th>وضعیت امروز</th><th>ثبت وضعیت</th></tr></thead><tbody>{roster.map(item => <tr key={item.id}><td>{item.student?.name}</td><td>{item.student?.student_number || '—'}</td><td>{item.stop?.name} · {item.stop?.planned_time?.slice(0,5) || '—'}</td><td>{thisStatus(item.roster_status)}</td><td><div className="inline-actions"><select className="input" value={statusDrafts[item.id] || ''} onChange={event => setStatusDrafts(current => ({ ...current, [item.id]: event.target.value }))}><option value="">انتخاب وضعیت</option><option value="boarded">سوار شد</option><option value="dropped_off">پیاده شد</option><option value="not_present">غایب از سرویس</option></select><button className="btn btn-secondary" disabled={working || !statusDrafts[item.id]} onClick={() => void recordStatus(item)}>ثبت</button></div></td></tr>)}</tbody></table></div> : <div className="empty">برای این تاریخ، فهرست فعالی وجود ندارد.</div>}
    </section>}
  </>;
}

function thisStatus(status?: string) {
  return status === 'boarded' ? 'سوار شد' : status === 'dropped_off' ? 'پیاده شد' : status === 'not_present' ? 'غایب از سرویس' : 'ثبت‌نشده';
}
