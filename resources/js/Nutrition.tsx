import { FormEvent, useEffect, useState } from 'react';
import { schoolApi } from './api';

type Row = Record<string, any>;
type Props = { role: string; canManage: boolean; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
const errorText = (error: any) => {
  const messages = error?.details && typeof error.details === 'object' ? Object.values(error.details).flat() : [];
  return (messages.find((value: any) => typeof value === 'string') as string | undefined) || error?.message || 'عملیات انجام نشد.';
};
import { formatDateTime24, toLocalDateTime24 } from './time24';
const persianDate = (value?: string) => formatDateTime24(value);
const localInput = (date: Date) => new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
const isoDateTime = (value: string) => value ? new Date(value).toISOString() : value;
const initialMenu = () => {
  const cutoff = new Date(Date.now() + 2 * 60 * 60 * 1000);
  const service = new Date(Date.now() + 3 * 60 * 60 * 1000);
  return { title: '', description: '', service_at: localInput(service), order_closes_at: localInput(cutoff), capacity: '' };
};
const statusLabel: Record<string, string> = {
  draft: 'پیش‌نویس', published: 'منتشرشده', cancelled: 'لغوشده',
  reserved: 'رزروشده', served: 'تحویل‌شده', not_collected: 'تحویل‌گرفته‌نشده',
};

export default function Nutrition({ role, canManage, flash }: Props) {
  const [menus, setMenus] = useState<Row[]>([]);
  const [orders, setOrders] = useState<Row[]>([]);
  const [orderQueueStatus, setOrderQueueStatus] = useState('reserved');
  const [students, setStudents] = useState<Row[]>([]);
  const [studentId, setStudentId] = useState('');
  const [menuDraft, setMenuDraft] = useState(initialMenu);
  const [editingMenu, setEditingMenu] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const load = async () => {
    setBusy(true);
    try {
      if (canManage) {
        const [menuResult, orderResult]: any[] = await Promise.all([
          schoolApi.nutritionAdminMenus('all'), schoolApi.nutritionOrderQueue(orderQueueStatus),
        ]);
        setMenus(menuResult?.data || []); setOrders(orderResult?.data || []);
      } else {
        const [menuResult, orderResult, studentResult]: any[] = await Promise.all([
          schoolApi.nutritionMenus(), schoolApi.nutritionMyOrders(), schoolApi.nutritionStudents(),
        ]);
        const nextStudents = studentResult?.data || [];
        setMenus(menuResult?.data || []); setOrders(orderResult?.data || []); setStudents(nextStudents);
        setStudentId(current => nextStudents.some((student: Row) => student.id === current) ? current : (nextStudents.length === 1 ? nextStudents[0].id : ''));
      }
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setBusy(false); }
  };

  useEffect(() => { void load(); }, [canManage, role, orderQueueStatus]);

  const saveMenu = async (event: FormEvent) => {
    event.preventDefault(); setBusy(true);
    const payload = { ...menuDraft, service_at: isoDateTime(menuDraft.service_at), order_closes_at: isoDateTime(menuDraft.order_closes_at), capacity: menuDraft.capacity === '' ? null : Number(menuDraft.capacity) };
    try {
      if (editingMenu) await schoolApi.updateNutritionMenu(editingMenu, payload);
      else await schoolApi.createNutritionMenu(payload);
      setEditingMenu(null); setMenuDraft(initialMenu()); await load();
      flash(editingMenu ? 'پیش‌نویس منو ویرایش شد.' : 'منوی وعده به‌صورت پیش‌نویس ثبت شد.');
    } catch (error) { flash(errorText(error), 'error'); }
    finally { setBusy(false); }
  };

  const editMenu = (menu: Row) => {
    setEditingMenu(menu.id);
    setMenuDraft({
      title: menu.title, description: menu.description || '',
      service_at: localInput(new Date(menu.service_at)),
      order_closes_at: localInput(new Date(menu.order_closes_at)),
      capacity: menu.capacity == null ? '' : String(menu.capacity),
    });
  };

  const changeMenuStatus = async (menu: Row, status: string) => {
    if (status === 'cancelled' && !window.confirm('منو لغو شود؟ همهٔ رزروهای فعال این وعده نیز لغو خواهند شد.')) return;
    setBusy(true);
    try { await schoolApi.updateNutritionMenuStatus(menu.id, status); await load(); flash(status === 'published' ? 'منو منتشر شد.' : 'منو و رزروهای فعال آن لغو شدند.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setBusy(false); }
  };

  const placeOrder = async (menu: Row) => {
    if (!studentId) { flash('برای رزرو، دانش‌آموز مرتبط را انتخاب کنید.', 'error'); return; }
    setBusy(true);
    try { await schoolApi.createNutritionOrder(menu.id, studentId); await load(); flash('رزرو وعده ثبت شد. این بخش پرداخت وجه را انجام نمی‌دهد.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setBusy(false); }
  };

  const cancelOrder = async (order: Row) => {
    if (!window.confirm('رزرو این وعده لغو شود؟')) return;
    setBusy(true);
    try { await schoolApi.cancelNutritionOrder(order.id); await load(); flash('رزرو لغو شد.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setBusy(false); }
  };

  const updateOrder = async (order: Row, status: string) => {
    setBusy(true);
    try { await schoolApi.updateNutritionOrderStatus(order.id, status); await load(); flash('وضعیت رزرو ثبت شد.'); }
    catch (error) { flash(errorText(error), 'error'); }
    finally { setBusy(false); }
  };

  return <>
    <section className="card"><div className="card-head"><div><h2>{canManage ? 'مدیریت منوی وعده‌های مدرسه' : 'وعده‌های قابل رزرو'}</h2><p>این بخش فقط برنامه‌ریزی و رزرو را ثبت می‌کند؛ پرداخت، هزینه، آلرژی و اطلاعات سلامت را پردازش نمی‌کند.</p></div><button className="btn btn-secondary" type="button" disabled={busy} onClick={() => void load()}>به‌روزرسانی</button></div>
      {canManage && <form className="form-stack" onSubmit={saveMenu}>
        <h3>{editingMenu ? 'ویرایش پیش‌نویس منو' : 'ساخت منوی جدید'}</h3>
        <div className="form-grid"><label className="field"><span>عنوان وعده</span><input className="input" required maxLength={180} value={menuDraft.title} onChange={event => setMenuDraft({ ...menuDraft, title: event.target.value })} placeholder="عنوانی که خانواده‌ها می‌بینند"/></label><label className="field"><span>زمان سرو</span><input className="input" type="text" dir="ltr" placeholder="YYYY-MM-DDTHH:MM" pattern="\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d" title="قالب ۲۴ساعته، مانند 2026-12-18T16:45" required value={menuDraft.service_at} onChange={event => setMenuDraft({ ...menuDraft, service_at: event.target.value })}/></label><label className="field"><span>پایان مهلت رزرو</span><input className="input" type="text" dir="ltr" placeholder="YYYY-MM-DDTHH:MM" pattern="\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d" title="قالب ۲۴ساعته، مانند 2026-12-18T16:45" required value={menuDraft.order_closes_at} onChange={event => setMenuDraft({ ...menuDraft, order_closes_at: event.target.value })}/></label><label className="field"><span>ظرفیت (خالی = بدون سقف)</span><input className="input" type="number" min="1" max="10000" value={menuDraft.capacity} onChange={event => setMenuDraft({ ...menuDraft, capacity: event.target.value })}/></label></div>
        <label className="field"><span>توضیح عمومی منو (بدون اطلاعات پزشکی/آلرژی)</span><textarea className="input textarea" maxLength={3000} value={menuDraft.description} onChange={event => setMenuDraft({ ...menuDraft, description: event.target.value })}/></label>
        <div className="inline-actions"><button className="btn btn-primary" type="submit" disabled={busy}>{busy ? 'در حال ثبت…' : editingMenu ? 'ذخیرهٔ ویرایش' : 'ذخیرهٔ پیش‌نویس منو'}</button>{editingMenu && <button className="btn btn-secondary" type="button" onClick={() => { setEditingMenu(null); setMenuDraft(initialMenu()); }}>انصراف از ویرایش</button>}</div>
      </form>}
      {busy && !menus.length ? <div className="loading"><span className="spinner"/>در حال بارگذاری…</div> : menus.length ? <div className="item-list">{menus.map(menu => <article className="list-item" key={menu.id}><div className="item-main"><div className="item-title"><b>{menu.title}</b><span className="status">{statusLabel[menu.status] || menu.status}</span></div><p>{menu.description || 'بدون توضیح'}</p><div className="meta">سرو: {persianDate(menu.service_at)} · پایان رزرو: {persianDate(menu.order_closes_at)} · رزرو فعال: {menu.reserved_count}{menu.capacity != null ? ` از ${menu.capacity}` : ' · ظرفیت بدون سقف'}</div>
        {canManage ? <div className="inline-actions">{menu.status === 'draft' && <><button className="btn btn-secondary" type="button" disabled={busy} onClick={() => editMenu(menu)}>ویرایش پیش‌نویس</button><button className="btn btn-primary" type="button" disabled={busy} onClick={() => void changeMenuStatus(menu, 'published')}>انتشار برای رزرو</button></>}{menu.status !== 'cancelled' && <button className="btn btn-secondary" type="button" disabled={busy} onClick={() => void changeMenuStatus(menu, 'cancelled')}>لغو منو</button>}</div> : <div className="inline-actions"><button className="btn btn-primary" type="button" disabled={busy || menu.status !== 'published' || new Date(menu.order_closes_at).getTime() <= Date.now() || new Date(menu.service_at).getTime() <= Date.now() || menu.available_capacity === 0 || !studentId} onClick={() => void placeOrder(menu)}>رزرو برای دانش‌آموز</button>{menu.available_capacity !== null && <span className="meta">ظرفیت باقی‌مانده: {menu.available_capacity}</span>}</div>}</div></article>)}</div> : <div className="empty"><span>◌</span><p>{canManage ? 'هنوز منویی ثبت نشده است.' : 'وعدهٔ قابل رزروی در دسترس نیست.'}</p></div>}
    </section>

    {!canManage && <section className="card"><div className="card-head"><div><h2>رزروهای من و خانواده</h2><p>برای لغو، باید پیش از پایان مهلت رزرو اقدام کنید.</p></div></div>
      {students.length > 1 && <label className="field"><span>دانش‌آموز</span><select className="input" value={studentId} onChange={event => setStudentId(event.target.value)}><option value="">انتخاب دانش‌آموز</option>{students.map(student => <option key={student.id} value={student.id}>{student.name} · {student.student_number || ''}</option>)}</select></label>}
      {orders.length ? <div className="item-list">{orders.map(order => <article className="list-item" key={order.id}><div className="item-main"><div className="item-title"><b>{order.menu?.title || 'منوی لغوشده'}</b><span className="status">{statusLabel[order.status] || order.status}</span></div><div className="meta">{order.student?.name} · سرو: {persianDate(order.menu?.service_at)}</div>{order.status === 'reserved' && order.menu?.status === 'published' && new Date(order.menu.order_closes_at).getTime() > Date.now() && new Date(order.menu.service_at).getTime() > Date.now() && <button className="btn btn-secondary" type="button" disabled={busy} onClick={() => void cancelOrder(order)}>لغو رزرو</button>}</div></article>)}</div> : <div className="empty"><p>رزروی برای حساب یا خانوادهٔ فعال ثبت نشده است.</p></div>}
    </section>}

    {canManage && <section className="card"><div className="card-head"><div><h2>فهرست رزروها</h2><p>نام و شماره دانش‌آموز فقط برای مدیریت مدرسه نمایش داده می‌شود.</p></div><label className="field"><span>وضعیت رزروها</span><select className="input" aria-label="وضعیت رزروها" value={orderQueueStatus} onChange={event => setOrderQueueStatus(event.target.value)}><option value="reserved">فعال</option><option value="all">همه</option><option value="cancelled">لغوشده</option><option value="served">تحویل‌شده</option><option value="not_collected">تحویل‌نگرفته</option></select></label></div>
      {orders.length ? <div className="table-wrap"><table><thead><tr><th>وعده</th><th>زمان سرو</th><th>دانش‌آموز</th><th>رزرو</th><th>عملیات</th></tr></thead><tbody>{orders.map(order => <tr key={order.id}><td>{order.menu?.title}</td><td>{persianDate(order.menu?.service_at)}</td><td>{order.student?.name} · {order.student?.student_number}</td><td>{statusLabel[order.status] || order.status}</td><td>{order.status === 'reserved' ? <div className="inline-actions"><button className="btn btn-secondary" type="button" disabled={busy} onClick={() => void updateOrder(order, 'cancelled')}>لغو</button>{new Date(order.menu?.service_at).getTime() <= Date.now() && <><button className="btn btn-primary" type="button" disabled={busy} onClick={() => void updateOrder(order, 'served')}>تحویل شد</button><button className="btn btn-quiet" type="button" disabled={busy} onClick={() => void updateOrder(order, 'not_collected')}>تحویل نشد</button></>}</div> : '—'}</td></tr>)}</tbody></table></div> : <div className="empty"><p>رزرو فعالی ثبت نشده است.</p></div>}
    </section>}
  </>;
}
