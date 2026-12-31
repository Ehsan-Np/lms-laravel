import { useState } from 'react';
import { Context, schoolApi } from './api';

type Row = Record<string, any>;

export default function AccountSettings({user,contexts,selectedOrg,selectedRole,onChooseContext,flash,onPhoneChanged}:{
  user:Row;
  contexts:Context[];
  selectedOrg:string|null;
  selectedRole:string|null;
  onChooseContext:(organizationId:string,role:string)=>void;
  flash:(message:string,kind?:'success'|'error'|'info')=>void;
  onPhoneChanged:()=>void;
}) {
  const [newPhone,setNewPhone]=useState('');
  const [currentPassword,setCurrentPassword]=useState('');
  const [code,setCode]=useState('');
  const [challengeId,setChallengeId]=useState('');
  const [busy,setBusy]=useState(false);
  const currentPhone=String(user?.phone||'');
  const maskedPhone=currentPhone?`${currentPhone.slice(0,4)}••••${currentPhone.slice(-3)}`:'ثبت نشده';
  const roleNames:Record<string,string>={organization_admin:'مدیر سازمان',school_manager:'مدیر مدرسه',teacher:'معلم',staff:'کارمند',finance:'مسئول مالی',guardian:'والد / سرپرست',student:'دانش‌آموز',platform_admin:'مدیر سامانه'};

  const requestCode=async()=>{
    setBusy(true);
    try {
      const result=await schoolApi.requestPhoneChange(newPhone.trim());
      setChallengeId(result.challenge_id);
      flash('کد تأیید به شماره‌ی جدید ارسال شد.');
    } catch(error) {
      flash(error instanceof Error?error.message:'درخواست کد تأیید انجام نشد.','error');
    } finally {setBusy(false);}
  };

  const confirm=async(event:React.FormEvent)=>{
    event.preventDefault();
    setBusy(true);
    try {
      await schoolApi.confirmPhoneChange({challenge_id:challengeId,code:code.trim(),current_password:currentPassword});
      onPhoneChanged();
    } catch(error) {
      flash(error instanceof Error?error.message:'تغییر شماره انجام نشد.','error');
    } finally {setBusy(false);}
  };

  return <div className="form-stack">
    <section className="card">
      <div className="card-head"><div><h2>حساب من</h2><p>نقش و فضای فعال را بررسی یا تغییر دهید.</p></div></div>
      <div className="form-note"><b>{user?.name||'کاربر'}</b> · شماره‌ی تأییدشده: {maskedPhone}</div>
      <div className="item-list">{contexts.map((context,index)=>{
        const active=context.organization_id===selectedOrg&&context.role===selectedRole;
        return <button key={`${context.organization_id}-${context.role}-${index}`} type="button" className={`context-option ${active?'chosen':''}`} aria-current={active?'true':undefined} onClick={()=>onChooseContext(context.organization_id,context.role)}>
          <span className="org-badge">⌂</span><span><b>{context.organization_name||'سازمان'}</b><small>{roleNames[context.role]||context.role}{active?' · فعال':''}</small></span><span>{active?'✓':'تغییر'}</span>
        </button>;
      })}</div>
      {!contexts.length&&<div className="form-note">برای این حساب فضای سازمانی فعالی ثبت نشده است.</div>}
    </section>

    <section className="card">
      <div className="card-head"><div><h2>تغییر شماره‌ی همراه</h2><p>برای تأیید شماره‌ی جدید، کد پیامکی و رمز فعلی حساب لازم است.</p></div></div>
      {!challengeId?<div className="form-stack">
        <label className="field"><span>شماره‌ی جدید</span><input className="input" value={newPhone} onChange={event=>setNewPhone(event.target.value)} inputMode="tel" autoComplete="tel" maxLength={30} placeholder="09xxxxxxxxx"/></label>
        <button type="button" className="btn btn-primary" disabled={busy||!newPhone.trim()} onClick={()=>void requestCode()}>{busy?'در حال ارسال…':'ارسال کد به شماره‌ی جدید'}</button>
      </div>:<form className="form-stack" onSubmit={confirm}>
        <div className="form-note">کد برای {newPhone} ارسال شده است. تا تأیید موفق، شماره‌ی فعلی تغییر نمی‌کند.</div>
        <label className="field"><span>کد پیامکی ۶ رقمی</span><input className="input" value={code} onChange={event=>setCode(event.target.value)} inputMode="numeric" autoComplete="one-time-code" maxLength={6} required/></label>
        <label className="field"><span>رمز فعلی حساب</span><input className="input" type="password" value={currentPassword} onChange={event=>setCurrentPassword(event.target.value)} autoComplete="current-password" required/></label>
        <div className="inline-actions"><button className="btn btn-primary" type="submit" disabled={busy||code.length!==6||!currentPassword}>{busy?'در حال تأیید…':'تأیید و تغییر شماره'}</button><button className="btn btn-secondary" type="button" disabled={busy} onClick={()=>{setChallengeId('');setCode('');setCurrentPassword('')}}>لغو</button></div>
        <div className="form-note">پس از تغییر، نشست‌های فعال باطل می‌شوند و لازم است دوباره وارد شوید.</div>
      </form>}
    </section>
  </div>;
}
