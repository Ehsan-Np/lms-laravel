import { type FormEvent, useEffect, useRef, useState } from 'react';
import { schoolApi } from './api';

type Row = Record<string, any>;
type Props = { role: string; canManage: boolean; flash: (text: string, kind?: 'success' | 'error' | 'info') => void };
const fa = (value: any) => value == null ? '—' : new Intl.NumberFormat('fa-IR').format(Number(value));
const blankBook = () => ({ title: '', author: '', publisher: '', isbn: '', subject: '', grade_level: '', language: '', description: '' });
const today = () => { const now = new Date(); return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10); };

export default function Library({ role, canManage, flash }: Props) {
  const [tab, setTab] = useState<'catalog' | 'mine' | 'manage'>('catalog');
  const [books, setBooks] = useState<Row[]>([]);
  const [bookQuery, setBookQuery] = useState('');
  const [bookPage, setBookPage] = useState(1);
  const [bookLastPage, setBookLastPage] = useState(1);
  const [loanRows, setLoanRows] = useState<Row[]>([]);
  const [loanStatus, setLoanStatus] = useState('open');
  const [myLoanStatus, setMyLoanStatus] = useState('open');
  const [loanPage, setLoanPage] = useState(1);
  const [loanLastPage, setLoanLastPage] = useState(1);
  const [loading, setLoading] = useState(false);
  const [working, setWorking] = useState(false);
  const [bookForm, setBookForm] = useState<any | null>(null);
  const [editingBookId, setEditingBookId] = useState<string | null>(null);
  const [activeBook, setActiveBook] = useState<Row | null>(null);
  const [copies, setCopies] = useState<Row[]>([]);
  const [barcodesText, setBarcodesText] = useState('');
  const [issueCopy, setIssueCopy] = useState<Row | null>(null);
  const [studentQuery, setStudentQuery] = useState('');
  const [studentOptions, setStudentOptions] = useState<Row[]>([]);
  const [selectedStudentId, setSelectedStudentId] = useState('');
  const [dueOn, setDueOn] = useState('');
  const [dueEdits, setDueEdits] = useState<Record<string, string>>({});
  const flashRef = useRef(flash);
  useEffect(() => { flashRef.current = flash; }, [flash]);

  useEffect(() => {
    let live = true;
    setLoading(true);
    schoolApi.libraryBooks(bookQuery.trim(), bookPage)
      .then((result: any) => { if (live) { setBooks(result?.data || []); setBookLastPage(Number(result?.last_page || 1)); } })
      .catch((error: any) => { if (live) flashRef.current(error?.message || 'بارگذاری فهرست کتاب‌ها ناموفق بود.', 'error'); })
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [bookQuery, bookPage]);

  useEffect(() => {
    if (tab === 'catalog') return;
    let live = true;
    setLoading(true);
    const request = tab === 'manage'
      ? schoolApi.libraryLoans(loanStatus, loanPage)
      : schoolApi.libraryMyLoans(loanPage, myLoanStatus);
    request.then((result: any) => {
      if (!live) return;
      setLoanRows(result?.data || []);
      setLoanLastPage(Number(result?.last_page || 1));
      setDueEdits(Object.fromEntries((result?.data || []).filter((loan: Row) => loan.status === 'open').map((loan: Row) => [loan.id, loan.due_on || ''])));
    }).catch((error: any) => { if (live) flashRef.current(error?.message || 'بارگذاری امانت‌ها ناموفق بود.', 'error'); })
      .finally(() => { if (live) setLoading(false); });
    return () => { live = false; };
  }, [tab, loanStatus, myLoanStatus, loanPage]);

  useEffect(() => {
    if (!issueCopy || selectedStudentId || studentQuery.trim().length < 2) { setStudentOptions([]); return; }
    let live = true;
    const timer = window.setTimeout(() => {
      schoolApi.libraryStudentOptions(studentQuery.trim())
        .then((result: any) => { if (live) setStudentOptions(result?.data || []); })
        .catch((error: any) => { if (live) flashRef.current(error?.message || 'جست‌وجوی دانش‌آموز ناموفق بود.', 'error'); });
    }, 250);
    return () => { live = false; window.clearTimeout(timer); };
  }, [issueCopy, studentQuery, selectedStudentId]);

  const loadCopies = async (book: Row) => {
    setActiveBook(book);
    setWorking(true);
    try {
      const result: any = await schoolApi.libraryCopies(book.id);
      setCopies(result?.data || []);
      setBarcodesText('');
    } catch (error: any) { flash(error?.message || 'دریافت نسخه‌های کتاب ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const reloadBooks = async () => {
    const result: any = await schoolApi.libraryBooks(bookQuery.trim(), bookPage);
    setBooks(result?.data || []);
    setBookLastPage(Number(result?.last_page || 1));
  };

  const saveBook = async (event: FormEvent) => {
    event.preventDefault();
    if (!bookForm) return;
    setWorking(true);
    try {
      if (editingBookId) await schoolApi.libraryUpdateBook(editingBookId, bookForm);
      else await schoolApi.libraryCreateBook(bookForm);
      flash(editingBookId ? 'مشخصات کتاب ذخیره شد.' : 'کتاب به فهرست افزوده شد.');
      setBookForm(null); setEditingBookId(null);
      await reloadBooks();
    } catch (error: any) { flash(error?.message || 'ذخیرهٔ مشخصات کتاب ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const addCopies = async (event: FormEvent) => {
    event.preventDefault();
    if (!activeBook) return;
    const barcodes = barcodesText.split(/[\n,;،]+/).map(value => value.trim()).filter(Boolean);
    if (!barcodes.length) { flash('حداقل یک بارکد وارد کنید.', 'error'); return; }
    setWorking(true);
    try {
      await schoolApi.libraryAddCopies(activeBook.id, barcodes);
      flash(`${fa(barcodes.length)} نسخه افزوده شد.`);
      setBarcodesText('');
      await loadCopies(activeBook);
      await reloadBooks();
    } catch (error: any) { flash(error?.message || 'افزودن نسخه‌ها ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const updateCopyStatus = async (copy: Row, status: string) => {
    setWorking(true);
    try {
      await schoolApi.libraryUpdateCopy(copy.id, status);
      flash('وضعیت نسخه تغییر کرد.');
      if (activeBook) await loadCopies(activeBook);
      await reloadBooks();
    } catch (error: any) { flash(error?.message || 'تغییر وضعیت نسخه ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const issue = async (event: FormEvent) => {
    event.preventDefault();
    if (!issueCopy || !selectedStudentId || !dueOn) return;
    setWorking(true);
    try {
      await schoolApi.libraryIssue({ copy_id: issueCopy.id, student_id: selectedStudentId, due_on: dueOn });
      flash('امانت ثبت شد.');
      setIssueCopy(null); setSelectedStudentId(''); setStudentQuery(''); setDueOn('');
      if (activeBook) await loadCopies(activeBook);
      await reloadBooks();
      if (tab === 'manage') {
        const result: any = await schoolApi.libraryLoans(loanStatus, loanPage);
        setLoanRows(result?.data || []); setLoanLastPage(Number(result?.last_page || 1));
      }
    } catch (error: any) { flash(error?.message || 'ثبت امانت ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const returnLoan = async (loan: Row) => {
    setWorking(true);
    try {
      await schoolApi.libraryReturn(loan.id);
      flash('عودت کتاب ثبت شد.');
      const result: any = await schoolApi.libraryLoans(loanStatus, loanPage);
      setLoanRows(result?.data || []); setLoanLastPage(Number(result?.last_page || 1));
      await reloadBooks();
    } catch (error: any) { flash(error?.message || 'ثبت عودت ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const renewLoan = async (loan: Row) => {
    const date = dueEdits[loan.id];
    if (!date) { flash('موعد جدید را انتخاب کنید.', 'error'); return; }
    setWorking(true);
    try {
      await schoolApi.libraryRenew(loan.id, date);
      flash('موعد امانت تمدید شد.');
      const result: any = await schoolApi.libraryLoans(loanStatus, loanPage);
      setLoanRows(result?.data || []); setLoanLastPage(Number(result?.last_page || 1));
    } catch (error: any) { flash(error?.message || 'تمدید امانت ناموفق بود.', 'error'); }
    finally { setWorking(false); }
  };

  const editBook = (book: Row) => {
    setEditingBookId(book.id);
    setBookForm({ title: book.title || '', author: book.author || '', publisher: book.publisher || '', isbn: book.isbn || '', subject: book.subject || '', grade_level: book.grade_level || '', language: book.language || '', description: book.description || '', status: book.status || 'active' });
  };

  const ownRole = ['student', 'guardian'].includes(role);
  return <>
    <div className="tabs">
      <button className={tab === 'catalog' ? 'on' : ''} onClick={() => setTab('catalog')}>فهرست کتاب‌ها</button>
      {ownRole && <button className={tab === 'mine' ? 'on' : ''} onClick={() => { setTab('mine'); setLoanPage(1); }}>امانت‌های مرتبط با من</button>}
      {canManage && <button className={tab === 'manage' ? 'on' : ''} onClick={() => { setTab('manage'); setLoanPage(1); }}>مدیریت امانت‌ها</button>}
      {canManage && tab === 'catalog' && <button className="btn btn-primary" onClick={() => { setEditingBookId(null); setBookForm(blankBook()); }}>＋ افزودن کتاب</button>}
    </div>

    {tab === 'catalog' && <section className="card">
      <div className="card-head"><div><h2>فهرست کتابخانه</h2><p>موجودی بر اساس نسخه‌های فیزیکی ثبت‌شده؛ جریمه در این نسخه محاسبه نمی‌شود.</p></div><input className="input" style={{maxWidth:260}} value={bookQuery} onChange={event => { setBookQuery(event.target.value); setBookPage(1); }} placeholder="جست‌وجوی عنوان، نویسنده یا ISBN" /></div>
      {loading ? <div className="loading"><span className="spinner"/>در حال دریافت فهرست</div> : books.length ? <div className="item-list">{books.map(book => <article className="list-item" key={book.id}><div className="item-icon blue">▤</div><div className="item-main"><div className="item-title"><b>{book.title}</b><span className={`status ${book.status === 'active' ? 'status-active' : 'status-draft'}`}>{book.status === 'active' ? 'فعال' : 'بایگانی'}</span></div><p>{[book.author, book.publisher, book.isbn].filter(Boolean).join(' · ') || 'جزئیات تکمیلی ثبت نشده'}</p><div className="meta">موضوع: {book.subject || '—'} · پایه: {book.grade_level || 'همه'} · نسخهٔ در دسترس: {fa(book.available_copies_count || 0)} از {fa(book.total_copies_count || 0)}</div></div>{canManage && <div className="inline-actions"><button className="btn btn-secondary" onClick={() => void loadCopies(book)}>نسخه‌ها</button><button className="btn btn-quiet" onClick={() => editBook(book)}>ویرایش</button></div>}</article>)}</div> : <div className="empty">کتابی برای نمایش وجود ندارد.</div>}
      {bookLastPage > 1 && <div className="pagination"><span>صفحهٔ {fa(bookPage)} از {fa(bookLastPage)}</span><div><button className="btn btn-secondary" disabled={bookPage <= 1 || loading} onClick={() => setBookPage(page => page - 1)}>قبلی</button><button className="btn btn-secondary" disabled={bookPage >= bookLastPage || loading} onClick={() => setBookPage(page => page + 1)}>بعدی</button></div></div>}
    </section>}

    {tab === 'mine' && <section className="card"><div className="card-head"><div><h2>امانت‌های مرتبط با حساب من</h2><p>{ownRole ? 'فقط امانت‌های دانش‌آموز یا فرزندان مرتبط نمایش داده می‌شود.' : 'برای مشاهدهٔ سوابق، وارد حساب دانش‌آموز یا سرپرست شوید.'}</p></div>{ownRole && <label className="field"><span>وضعیت امانت</span><select className="input" value={myLoanStatus} onChange={event => { setMyLoanStatus(event.target.value); setLoanPage(1); }}><option value="open">فعال</option><option value="returned">عودت‌شده</option><option value="all">همه</option></select></label>}</div>{!ownRole ? <div className="empty">این فهرست برای حساب دانش‌آموز و سرپرست در دسترس است.</div> : loading ? <div className="loading"><span className="spinner"/>در حال دریافت امانت‌ها</div> : loanRows.length ? <LoanTable rows={loanRows} canManage={false} working={working} dueEdits={dueEdits} setDueEdits={setDueEdits} onReturn={returnLoan} onRenew={renewLoan}/> : <div className="empty">امانت فعالی برای نمایش نیست.</div>}</section>}

    {tab === 'manage' && canManage && <section className="card"><div className="card-head"><div><h2>گردش امانت‌ها</h2><p>ثبت امانت نیازمند دانش‌آموز فعال، نسخهٔ موجود و موعد عودت است.</p></div><div style={{display:'flex',gap:8,alignItems:'center'}}><label className="field"><span>وضعیت</span><select className="input" value={loanStatus} onChange={event => { setLoanStatus(event.target.value); setLoanPage(1); }}><option value="open">فعال</option><option value="returned">عودت‌شده</option><option value="all">همه</option></select></label><button className="btn btn-primary" onClick={() => setTab('catalog')}>ثبت امانت از نسخه‌ها</button></div></div>{loading ? <div className="loading"><span className="spinner"/>در حال دریافت امانت‌ها</div> : loanRows.length ? <LoanTable rows={loanRows} canManage working={working} dueEdits={dueEdits} setDueEdits={setDueEdits} onReturn={returnLoan} onRenew={renewLoan}/> : <div className="empty">امانتی مطابق فیلتر پیدا نشد.</div>}{loanLastPage > 1 && <div className="pagination"><span>صفحهٔ {fa(loanPage)} از {fa(loanLastPage)}</span><div><button className="btn btn-secondary" disabled={loanPage <= 1 || loading} onClick={() => setLoanPage(page => page - 1)}>قبلی</button><button className="btn btn-secondary" disabled={loanPage >= loanLastPage || loading} onClick={() => setLoanPage(page => page + 1)}>بعدی</button></div></div>}</section>}

    {activeBook && canManage && <section className="card"><div className="card-head"><div><h2>نسخه‌های «{activeBook.title}»</h2><p>بارکد هر نسخه باید در سطح مدرسه یکتا باشد.</p></div><button className="btn btn-quiet" onClick={() => { setActiveBook(null); setCopies([]); }}>بستن</button></div><form className="form-stack" onSubmit={addCopies}><label className="field"><span>بارکدها (هر خط یا جداشده با ویرگول)</span><textarea className="input textarea" value={barcodesText} onChange={event => setBarcodesText(event.target.value)} maxLength={22000} placeholder="مثال: LIB-0001" /></label><button className="btn btn-secondary" type="submit" disabled={working}>افزودن نسخه‌ها</button></form>{copies.length ? <div className="table-wrap" style={{marginTop:14}}><table><thead><tr><th>بارکد</th><th>وضعیت</th><th>امانت فعال</th><th>عملیات</th></tr></thead><tbody>{copies.map(copy => <tr key={copy.id}><td>{copy.barcode}</td><td>{copy.status}</td><td>{copy.current_loan ? `${copy.current_loan.student?.name || '—'} · موعد ${copy.current_loan.due_on}` : '—'}</td><td><div className="inline-actions">{copy.status === 'available' && <button className="btn btn-primary" disabled={working} onClick={() => { setIssueCopy(copy); setStudentOptions([]); setSelectedStudentId(''); setStudentQuery(''); setDueOn(''); }}>امانت دادن</button>}{copy.status !== 'loaned' && <select className="input" style={{maxWidth:150}} value={copy.status} disabled={working} onChange={event => void updateCopyStatus(copy, event.target.value)}><option value="available">موجود</option><option value="lost">مفقود</option><option value="retired">خارج از چرخه</option></select>}</div></td></tr>)}</tbody></table></div> : <div className="empty">نسخه‌ای ثبت نشده است.</div>}</section>}

    {bookForm && canManage && <div className="modal-backdrop"><form className="modal wide form-stack" onSubmit={saveBook}><div className="modal-head"><h2>{editingBookId ? 'ویرایش کتاب' : 'افزودن کتاب'}</h2><button className="btn btn-quiet" type="button" onClick={() => { setBookForm(null); setEditingBookId(null); }}>بستن</button></div><div className="form-grid">{[['title','عنوان'],['author','نویسنده'],['publisher','ناشر'],['isbn','ISBN'],['subject','موضوع'],['grade_level','پایه/مقطع'],['language','زبان']].map(([key,label])=><label key={key} className="field"><span>{label}{key === 'title' ? ' *' : ''}</span><input className="input" required={key==='title'} maxLength={key==='title'?240:key==='author'||key==='publisher'?180:key==='isbn'?24:120} value={bookForm[key] || ''} onChange={event => setBookForm((current: Row) => ({...current,[key]:event.target.value}))}/></label>)}</div><label className="field"><span>توضیحات</span><textarea className="input textarea" maxLength={1500} value={bookForm.description || ''} onChange={event => setBookForm((current: Row) => ({...current,description:event.target.value}))}/></label>{editingBookId && <label className="field"><span>وضعیت عنوان</span><select className="input" value={bookForm.status} onChange={event => setBookForm((current: Row) => ({...current,status:event.target.value}))}><option value="active">فعال</option><option value="archived">بایگانی</option></select></label>}<div className="modal-actions"><button className="btn btn-primary" type="submit" disabled={working}>{working?'در حال ذخیره…':'ذخیره'}</button><button className="btn btn-secondary" type="button" onClick={() => { setBookForm(null); setEditingBookId(null); }}>لغو</button></div></form></div>}

    {issueCopy && <div className="modal-backdrop"><form className="modal form-stack" onSubmit={issue}><div className="modal-head"><h2>ثبت امانت نسخهٔ {issueCopy.barcode}</h2><button className="btn btn-quiet" type="button" onClick={() => setIssueCopy(null)}>بستن</button></div><label className="field"><span>جست‌وجوی دانش‌آموز (نام یا شماره)</span><input className="input" value={studentQuery} onChange={event => { setStudentQuery(event.target.value); setSelectedStudentId(''); }} minLength={2} placeholder="حداقل دو نویسه" /></label>{studentOptions.length > 0 && <div className="item-list">{studentOptions.map(student => <button type="button" className="conversation-option" key={student.id} onClick={() => { setSelectedStudentId(student.id); setStudentQuery(`${student.name} · ${student.student_number || student.grade || ''}`); setStudentOptions([]); }}><span className="avatar">♙</span><span><b>{student.name}</b><small>{student.student_number || '—'} · {student.grade || '—'}</small></span></button>)}</div>}{selectedStudentId && <p className="form-note">دانش‌آموز انتخاب شده است.</p>}<label className="field"><span>موعد عودت</span><input className="input" type="date" min={today()} value={dueOn} onChange={event => setDueOn(event.target.value)} required /></label><div className="modal-actions"><button className="btn btn-primary" type="submit" disabled={working || !selectedStudentId || !dueOn}>{working?'در حال ثبت…':'ثبت امانت'}</button><button className="btn btn-secondary" type="button" onClick={() => setIssueCopy(null)}>لغو</button></div></form></div>}
  </>;
}

function LoanTable({ rows, canManage, working, dueEdits, setDueEdits, onReturn, onRenew }: { rows: Row[]; canManage: boolean; working: boolean; dueEdits: Record<string,string>; setDueEdits: (update: any) => void; onReturn: (loan: Row) => void; onRenew: (loan: Row) => void }) {
  return <div className="table-wrap"><table><thead><tr><th>عنوان کتاب</th>{canManage&&<th>دانش‌آموز</th>}<th>بارکد</th><th>امانت</th><th>موعد</th><th>وضعیت</th>{canManage&&<th>عملیات</th>}</tr></thead><tbody>{rows.map(loan => <tr key={loan.id}><td>{loan.book?.title || '—'}</td>{canManage&&<td>{loan.student?.name || '—'} · {loan.student?.student_number || '—'}</td>}<td>{loan.copy?.barcode || '—'}</td><td>{loan.issued_on || '—'}</td><td>{loan.due_on || '—'}</td><td><span className={`status ${loan.status==='returned'?'status-active':loan.is_overdue?'status-cancelled':'status-pending'}`}>{loan.status==='returned'?'عودت‌شده':loan.is_overdue?'دیرکرد':'فعال'}</span></td>{canManage&&<td><div className="form-stack">{loan.status==='open'&&<><input className="input" type="date" min={loan.due_on} value={dueEdits[loan.id] || ''} onChange={event => setDueEdits((current: Record<string,string>) => ({...current,[loan.id]:event.target.value}))}/><div className="inline-actions"><button className="btn btn-secondary" disabled={working} onClick={() => onRenew(loan)}>تمدید</button><button className="btn btn-primary" disabled={working} onClick={() => onReturn(loan)}>ثبت عودت</button></div></>}</div></td>}</tr>)}</tbody></table></div>;
}
