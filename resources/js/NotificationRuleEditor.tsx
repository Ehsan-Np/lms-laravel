import { type FormEvent, useEffect, useState } from 'react';

type Rule = Record<string, any>;
type Props = { data: Rule[]; save: (value: Rule) => void };
const audiences = ['guardian', 'student', 'teacher', 'staff', 'user'];
const channelOptions = ['in_app', 'bot', 'sms'];

export default function NotificationRuleEditor({ data, save }: Props) {
  const [eventKey, setEventKey] = useState('announcement.published');
  const [audience, setAudience] = useState('guardian');
  const [channels, setChannels] = useState<string[]>(['in_app']);
  const [enabled, setEnabled] = useState(true);
  const [immediate, setImmediate] = useState(true);
  const [deferMinutes, setDeferMinutes] = useState('15');
  const [smsFallback, setSmsFallback] = useState(false);
  const [titleTemplate, setTitleTemplate] = useState('');
  const [bodyTemplate, setBodyTemplate] = useState('');

  useEffect(() => {
    const rule = data.find(item => item.event_key === eventKey && item.audience === audience);
    setChannels(rule?.channels || ['in_app']);
    setEnabled(rule?.enabled ?? true);
    setImmediate(rule?.immediate ?? true);
    setDeferMinutes(String(rule?.defer_minutes || 15));
    setSmsFallback(rule?.sms_fallback ?? false);
    setTitleTemplate(rule?.title_template || '');
    setBodyTemplate(rule?.body_template || '');
  }, [data, eventKey, audience]);

  const submit = (event: FormEvent) => {
    event.preventDefault();
    save({
      event_key: eventKey.trim(), audience, channels, enabled, immediate,
      defer_minutes: Number(deferMinutes), sms_fallback: smsFallback,
      title_template: titleTemplate.trim() || null,
      body_template: bodyTemplate.trim() || null,
    });
  };

  return <>
    <div className="item-list compact">{data.map(rule => <button type="button" className="rule-row" key={rule.id} onClick={() => { setEventKey(rule.event_key); setAudience(rule.audience); }}><b>{rule.event_key}</b><span>{rule.audience}</span><span>{(rule.channels || []).join(', ')} · {rule.immediate === false ? `با تأخیر ${rule.defer_minutes} دقیقه` : 'فوری'}</span><span>{rule.enabled ? 'فعال' : 'غیرفعال'}</span></button>)}</div>
    <form className="form-stack" onSubmit={submit}>
      <div className="form-grid">
        <label className="field"><span>کلید رویداد</span><input className="input" maxLength={100} required value={eventKey} onChange={event => setEventKey(event.target.value)}/></label>
        <label className="field"><span>مخاطب</span><select className="input" value={audience} onChange={event => setAudience(event.target.value)}>{audiences.map(value => <option key={value} value={value}>{value}</option>)}</select></label>
      </div>
      <div className="channel-picks">{channelOptions.map(channel => <label key={channel}><input type="checkbox" checked={channels.includes(channel)} onChange={event => setChannels(current => event.target.checked ? [...new Set([...current, channel])] : current.filter(value => value !== channel))}/>{channel}</label>)}</div>
      <div className="choice-box"><label><input type="checkbox" checked={enabled} onChange={event => setEnabled(event.target.checked)}/> فعال‌سازی rule و کانال بیرونی</label><label><input type="checkbox" checked={immediate} onChange={event => setImmediate(event.target.checked)}/> ارسال بیرونی فوری</label><label><input type="checkbox" checked={smsFallback} onChange={event => setSmsFallback(event.target.checked)}/> fallback پیامک در صورت نبود ربات</label></div>
      {!immediate && <label className="field"><span>تأخیر ارسال (دقیقه، ۱ تا ۱۴۴۰)</span><input className="input" type="number" min={1} max={1440} value={deferMinutes} onChange={event => setDeferMinutes(event.target.value)} required/></label>}
      <label className="field"><span>قالب عنوان درون‌برنامه‌ای</span><input className="input" maxLength={160} value={titleTemplate} onChange={event => setTitleTemplate(event.target.value)} placeholder="در صورت خالی‌بودن، عنوان پیش‌فرض استفاده می‌شود"/></label>
      <label className="field"><span>قالب متن اعلان</span><textarea className="input textarea" rows={4} maxLength={2000} value={bodyTemplate} onChange={event => setBodyTemplate(event.target.value)} placeholder="در صورت خالی‌بودن، متن پیش‌فرض همان رویداد استفاده می‌شود"/></label>
      <p className="form-note">متغیرهای مجاز: {'{student_name}'}, {'{school_name}'}, {'{date}'}, {'{classroom}'}, {'{count}'}, {'{threshold}'}؛ متغیر ناشناخته در سرور رد می‌شود. متن قالب در پیامک/ربات و صندوق درون‌برنامه‌ای یکسان است.</p>
      <button className="btn btn-primary" type="submit" disabled={!eventKey.trim() || channels.length === 0}>ذخیرهٔ قاعده و قالب</button>
    </form>
  </>;
}
