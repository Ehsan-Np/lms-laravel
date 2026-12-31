import { FormEvent, useCallback, useEffect, useState } from 'react';
import { schoolApi } from './api';
import ExamRunner from './ExamRunner';
import MathText from './MathText';
import { StemFigure as StemFigureView } from './StemMedia';
import type { ReactNode } from 'react';

type Row = Record<string, any>;
const fa=(value:any)=>value==null?'—':new Intl.NumberFormat('fa-IR').format(Number(value));
import { formatDateTime24 } from './time24';
const date=(value:any)=>formatDateTime24(value);
const errorText=(error:any)=>error?.message||'انجام درخواست ممکن نشد.';
const answerText=(value:any)=>value&&typeof value==='object'&&!Array.isArray(value)?`${value.value??''} ${value.unit||value.accepted_units?.[0]||''}`.trim():Array.isArray(value)?value.join('، '):String(value??'—');

function Button({children,onClick,type='button',disabled=false}:{children:ReactNode;onClick?:()=>void;type?:'button'|'submit';disabled?:boolean}){return <button type={type} onClick={onClick} disabled={disabled} className="btn btn-primary">{children}</button>}
function Field({label,children}:{label:string;children:ReactNode}){return <label className="field"><span>{label}</span>{children}</label>}

export default function GuestExamPage({shareToken}:{shareToken:string}){
 const storageKey=`schoolyar.guest-exam.${shareToken}`;const [exam,setExam]=useState<Row|null>(null);const [attempt,setAttempt]=useState<Row|null>(null);const [attemptToken,setAttemptToken]=useState('');const [attemptOpen,setAttemptOpen]=useState(false);const [finished,setFinished]=useState<Row|null>(null);const [firstName,setFirstName]=useState('');const [lastName,setLastName]=useState('');const [busy,setBusy]=useState(false);const [loading,setLoading]=useState(true);const [error,setError]=useState('');const [notice,setNotice]=useState('');
 const flash=useCallback((text:string)=>{setNotice(text);window.setTimeout(()=>setNotice(''),5000)},[]);const notOpen=Boolean(exam?.opens_at&&Date.now()<new Date(exam.opens_at).getTime());
 useEffect(()=>{let live=true;(async()=>{try{const info=await schoolApi.guestExamInfo(shareToken);if(!live)return;setExam(info.exam);const saved=JSON.parse(sessionStorage.getItem(storageKey)||'null');if(saved?.attemptId&&saved?.token){setAttemptToken(saved.token);try{const current=await schoolApi.guestExamAttempt(saved.attemptId,saved.token);if(!live)return;if(current.status==='in_progress'){setAttempt(current);setAttemptOpen(false)}else setFinished(current)}catch{sessionStorage.removeItem(storageKey);setAttemptToken('')}}}catch(e){if(live)setError(errorText(e))}finally{if(live)setLoading(false)}})();return()=>{live=false}},[shareToken,storageKey]);
 const start=async(event:FormEvent)=>{event.preventDefault();setBusy(true);setError('');try{const response=await schoolApi.startGuestExam(shareToken,firstName,lastName);const token=response.guest_attempt_token;setAttemptToken(token);setAttempt(response);setAttemptOpen(true);sessionStorage.setItem(storageKey,JSON.stringify({attemptId:response.attempt_id,token}));setFirstName('');setLastName('')}catch(e){setError(errorText(e))}finally{setBusy(false)}};
 const complete=useCallback(async()=>{if(!attempt?.attempt_id||!attemptToken)return;try{const result=await schoolApi.guestExamAttempt(attempt.attempt_id,attemptToken);setFinished(result);setAttempt(null);setAttemptOpen(false)}catch(e){setError(errorText(e))}},[attempt?.attempt_id,attemptToken]);
 const resume=()=>{if(attempt)setAttemptOpen(true)};const closeAttempt=()=>setAttemptOpen(false);
 return <div className="guest-exam-page"><div className="guest-exam-wrap"><header className="guest-exam-header"><div className="eyebrow">آزمون اشتراکی</div><h1>{exam?.title||'آزمون دانش‌آموزی'}</h1><p>برای شرکت در آزمون نیازی به ساخت حساب یا ورود نیست.</p></header>
  {notice&&<div className="notice notice-info" role="status">{notice}</div>}{loading?<div className="card"><p>در حال بارگذاری آزمون…</p></div>:error&&!exam?<div className="card"><h2>لینک در دسترس نیست</h2><p>{error}</p><p>ممکن است لینک غیرفعال یا مهلت آزمون تمام شده باشد.</p></div>:exam&&<>
   <section className="card guest-exam-card"><h2>دستورالعمل آزمون</h2>{exam.instructions?<p className="guest-instructions">{exam.instructions}</p>:<p>دستورالعمل جداگانه‌ای ثبت نشده است.</p>}<div className="guest-exam-meta"><span>مدت: {fa(Math.ceil(exam.duration_seconds/60))} دقیقه</span><span>تعداد سؤال: {fa(exam.question_count)}</span><span>مهلت پایان: {date(exam.closes_at)}</span></div><p className="form-note">سقف تلاش برای نام و نام خانوادگی واردشده اعمال می‌شود. نام واردشده احراز هویت نمی‌شود؛ لینک را فقط برای شرکت‌کنندگان موردنظر بفرستید.</p></section>
   {error&&<div className="form-error" role="alert">{error}</div>}
   {finished?<section className="card"><h2>پاسخ‌نامه ثبت شد</h2><p>وضعیت: {finished.status==='graded'?'تصحیح‌شده':finished.status==='pending_grading'?'در انتظار تصحیح':'ثبت‌شده'}</p>{finished.status==='graded'&&<p>نمره: {finished.score}</p>}{finished.review?.length>0&&<div className="guest-result-review"><h3>بازخورد و پاسخ‌های تصحیح‌شده</h3>{finished.review.map((item:Row,index:number)=><div className="question" key={item.question_id}><b>{fa(index+1)}. <MathText>{item.prompt}</MathText></b><p>پاسخ شما: {answerText(item.answer)}</p><p>پاسخ صحیح: {answerText(item.correct_answer)}</p>{item.figures?.map((figure:any)=><StemFigureView key={figure.id} figure={figure}/>)}{item.explanation&&<p><MathText>{item.explanation}</MathText></p>}</div>)}</div>}</section>:attempt&&attemptOpen?<div/>:attempt?<section className="card"><h2>تلاش شما ذخیره شده است</h2><p>می‌توانید آزمون را در همین مرورگر ادامه دهید.</p><Button onClick={resume}>ادامه آزمون</Button></section>:<section className="card"><h2>شروع آزمون</h2><form className="form-stack" onSubmit={start}><Field label="نام"><input className="input" autoComplete="given-name" maxLength={100} value={firstName} onChange={e=>setFirstName(e.target.value)} required/></Field><Field label="نام خانوادگی"><input className="input" autoComplete="family-name" maxLength={100} value={lastName} onChange={e=>setLastName(e.target.value)} required/></Field>{notOpen&&<p className="form-note">آزمون از {date(exam.opens_at)} قابل شروع است.</p>}<Button type="submit" disabled={busy||notOpen}>{busy?'در حال آماده‌سازی…':notOpen?'هنوز زمان آزمون نرسیده':'ورود به آزمون'}</Button></form></section>}
  </>}
  <footer className="guest-exam-footer">این لینک آزمون عمومی است؛ نام واردشده فقط برای نمایش در نتایج استفاده می‌شود.</footer>
  {attempt&&attemptOpen&&<ExamRunner attempt={attempt} guestToken={attemptToken} onComplete={complete} flash={(message)=>flash(message)} close={closeAttempt}/>}
 </div></div>;
}

