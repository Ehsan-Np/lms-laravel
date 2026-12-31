import { PointerEvent, useId, useState } from 'react';

export type CanvasElement = {
  id: string; type: 'line'|'arrow'|'rect'|'circle'|'ellipse'|'triangle'|'polygon'|'text'|'axes'|'grid';
  x: number; y: number; w: number; h: number; label: string; color: string; fill: string; points?: string;
};
const types: [CanvasElement['type'], string][] = [
  ['line','خط'],['arrow','پیکان'],['rect','مستطیل'],['circle','دایره'],['ellipse','بیضی'],['triangle','مثلث'],['polygon','چندضلعی'],['text','برچسب متنی'],['axes','محور مختصات'],['grid','شبکه'],
];
const id = () => globalThis.crypto?.randomUUID?.() ?? `shape-${Date.now()}-${Math.random().toString(36).slice(2)}`;
const create = (type: CanvasElement['type']): CanvasElement => ({id:id(),type,x:130,y:95,w:type==='circle'?100:180,h:type==='circle'?100:120,label:type==='text'?'برچسب':type==='axes'?'x / y':'',color:'#5e50b5',fill:type==='rect'||type==='circle'||type==='ellipse'?'#eeebff':'none',points:'300,55; 430,180; 360,290; 235,215'});
const safeColor = (value:string) => /^#[0-9a-f]{6}$/i.test(value) ? value : '#5e50b5';
const safePoints = (value:string) => value.split(';').map(pair=>pair.trim().split(',').map(Number)).filter(pair=>pair.length===2&&pair.every(n=>Number.isFinite(n)&&Math.abs(n)<=600)).map(pair=>pair.join(',')).join(' ') || '0,0 100,0 70,80 0,70';

export function DiagramEditor({elements,onChange}:{elements:CanvasElement[];onChange:(items:CanvasElement[])=>void}) {
  const [kind,setKind]=useState<CanvasElement['type']>('line');const [selected,setSelected]=useState('');const [drag,setDrag]=useState<{id:string;dx:number;dy:number}|null>(null);
  const patch=(key:string,values:Partial<CanvasElement>)=>onChange(elements.map(item=>item.id===key?{...item,...values}:item));
  const coordinate=(event:PointerEvent<SVGElement>)=>{const current=event.currentTarget as SVGGraphicsElement;const root=current instanceof SVGSVGElement?current:current.ownerSVGElement;const rect=root?.getBoundingClientRect();if(!rect)return{x:0,y:0};return {x:(event.clientX-rect.left)*600/rect.width,y:(event.clientY-rect.top)*360/rect.height}};
  const startDrag=(event:PointerEvent<SVGElement>,item:CanvasElement)=>{event.stopPropagation();const point=coordinate(event);setSelected(item.id);setDrag({id:item.id,dx:point.x-item.x,dy:point.y-item.y});(event.currentTarget as SVGElement).setPointerCapture?.(event.pointerId)};
  const move=(event:PointerEvent<SVGSVGElement>)=>{if(!drag)return;const point=coordinate(event);patch(drag.id,{x:Math.max(0,Math.min(580,point.x-drag.dx)),y:Math.max(0,Math.min(340,point.y-drag.dy))})};
  const add=()=>{if(elements.length>=40)return;const item=create(kind);onChange([...elements,item]);setSelected(item.id)};
  const current=elements.find(item=>item.id===selected);
  return <div className="question-canvas-editor">
    <div className="question-canvas-toolbar"><select className="input" aria-label="ابزار ترسیم" value={kind} onChange={e=>setKind(e.target.value as CanvasElement['type'])}>{types.map(([v,l])=><option value={v} key={v}>{l}</option>)}</select><button type="button" className="btn btn-secondary" disabled={elements.length>=40} onClick={add}>افزودن به بوم</button><button type="button" className="btn btn-quiet" disabled={!current} onClick={()=>{onChange(elements.filter(x=>x.id!==selected));setSelected('')}}>حذف انتخاب</button><span>{elements.length}/۴۰ · اجزا را با ماوس یا لمس جابه‌جا کنید</span></div>
    <svg className="question-canvas" viewBox="0 0 600 360" role="img" aria-label="بوم برداری سؤال؛ عناصر را با ماوس یا لمس جابه‌جا کنید" onPointerMove={move} onPointerUp={()=>setDrag(null)} onPointerLeave={()=>setDrag(null)} onPointerDown={()=>setSelected('')}>
      <defs><pattern id="qcanvas-grid" width="24" height="24" patternUnits="userSpaceOnUse"><path d="M24 0H0V24" fill="none" stroke="#e8eaf1" strokeWidth="1"/></pattern><marker id="qcanvas-arrow" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto"><path d="M0 0L8 4L0 8Z" fill="#5e50b5"/></marker></defs>
      <rect width="600" height="360" fill="url(#qcanvas-grid)" onPointerDown={event=>event.stopPropagation()}/>
      {elements.map(item=><g key={item.id} transform={`translate(${item.x} ${item.y})`} onPointerDown={event=>startDrag(event,item)} className={`question-canvas-item ${item.id===selected?'selected':''}`}>
        {item.type==='line'&&<line x1="0" y1="0" x2={item.w} y2={item.h} stroke={safeColor(item.color)} strokeWidth="3"/>}
        {item.type==='arrow'&&<line x1="0" y1="0" x2={item.w} y2={item.h} stroke={safeColor(item.color)} strokeWidth="3" markerEnd="url(#qcanvas-arrow)"/>}
        {item.type==='rect'&&<rect width={item.w} height={item.h} fill={item.fill==='none'?'transparent':safeColor(item.fill)} stroke={safeColor(item.color)} strokeWidth="3"/>}
        {item.type==='circle'&&<circle cx={item.w/2} cy={item.h/2} r={Math.min(item.w,item.h)/2} fill={item.fill==='none'?'transparent':safeColor(item.fill)} stroke={safeColor(item.color)} strokeWidth="3"/>}
        {item.type==='ellipse'&&<ellipse cx={item.w/2} cy={item.h/2} rx={item.w/2} ry={item.h/2} fill={item.fill==='none'?'transparent':safeColor(item.fill)} stroke={safeColor(item.color)} strokeWidth="3"/>}
        {item.type==='triangle'&&<polygon points={`0,${item.h} ${item.w/2},0 ${item.w},${item.h}`} fill="transparent" stroke={safeColor(item.color)} strokeWidth="3"/>}
        {item.type==='polygon'&&<polygon points={safePoints(item.points||'0,0; 100,0; 70,80; 0,70')} fill="transparent" stroke={safeColor(item.color)} strokeWidth="3"/>}
        {item.type==='axes'&&<g stroke={safeColor(item.color)} strokeWidth="2"><path d={`M0 ${item.h}H${item.w} M0 ${item.h}V0`} markerEnd="url(#qcanvas-arrow)"/><text x={item.w-12} y={item.h-8} fill={safeColor(item.color)} stroke="none">x</text><text x="6" y="14" fill={safeColor(item.color)} stroke="none">y</text></g>}
        {item.type==='grid'&&<g stroke={safeColor(item.color)} strokeOpacity=".55" strokeWidth="1">{Array.from({length:Math.max(2,Math.min(20,Math.floor(item.w/20)))},(_,n)=><line key={`v${n}`} x1={n*20} y1="0" x2={n*20} y2={item.h}/>)}{Array.from({length:Math.max(2,Math.min(15,Math.floor(item.h/20)))},(_,n)=><line key={`h${n}`} x1="0" y1={n*20} x2={item.w} y2={n*20}/>)}</g>}
        {item.type==='text'&&<text x="0" y="0" fill={safeColor(item.color)} fontSize="20" fontWeight="600">{item.label||'برچسب'}</text>}
        {item.label&&item.type!=='text'&&item.type!=='axes'&&<text x="0" y={item.h+20} fill={safeColor(item.color)} fontSize="16">{item.label}</text>}
        <rect x="-8" y="-8" width={Math.max(16,item.w+16)} height={Math.max(16,item.h+16)} fill="transparent" stroke="transparent"/>
      </g>)}
    </svg>
    {current&&<div className="question-canvas-properties"><label className="field"><span>برچسب</span><input className="input" maxLength={80} value={current.label} onChange={e=>patch(current.id,{label:e.target.value})}/></label><label className="field"><span>رنگ خط</span><input className="input canvas-color" type="color" value={safeColor(current.color)} onChange={e=>patch(current.id,{color:e.target.value})}/></label>{['x','y','w','h'].map(key=><label className="field" key={key}><span>{key}</span><input className="input" type="number" min="0" max="600" value={current[key as keyof CanvasElement] as number} onChange={e=>patch(current.id,{[key]:Number(e.target.value)})}/></label>)}{current.type==='polygon'&&<label className="field canvas-points"><span>رئوس چندضلعی، نسبت به مبدأ شکل (x,y;...)</span><input className="input" maxLength={240} value={current.points||''} onChange={e=>patch(current.id,{points:e.target.value})}/></label>}</div>}
  </div>;
}

export function DiagramScene({elements}:{elements:CanvasElement[]}) {
  const marker=`qscene-${useId().replace(/:/g,'')}`;
  return <svg viewBox="0 0 600 360" role="img" aria-label="شکل برداری طراحی‌شده توسط طراح"><defs><marker id={marker} markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto"><path d="M0 0L8 4L0 8Z" fill="#5e50b5"/></marker></defs>{elements.map(item=><g key={item.id} transform={`translate(${item.x} ${item.y})`}>
    {item.type==='line'&&<line x1="0" y1="0" x2={item.w} y2={item.h} stroke={safeColor(item.color)} strokeWidth="3"/>}
    {item.type==='arrow'&&<line x1="0" y1="0" x2={item.w} y2={item.h} stroke={safeColor(item.color)} strokeWidth="3" markerEnd={`url(#${marker})`}/>}
    {item.type==='rect'&&<rect width={item.w} height={item.h} fill={item.fill==='none'?'transparent':safeColor(item.fill)} stroke={safeColor(item.color)} strokeWidth="3"/>}
    {item.type==='circle'&&<circle cx={item.w/2} cy={item.h/2} r={Math.min(item.w,item.h)/2} fill={item.fill==='none'?'transparent':safeColor(item.fill)} stroke={safeColor(item.color)} strokeWidth="3"/>}
    {item.type==='ellipse'&&<ellipse cx={item.w/2} cy={item.h/2} rx={item.w/2} ry={item.h/2} fill={item.fill==='none'?'transparent':safeColor(item.fill)} stroke={safeColor(item.color)} strokeWidth="3"/>}
    {item.type==='triangle'&&<polygon points={`0,${item.h} ${item.w/2},0 ${item.w},${item.h}`} fill="transparent" stroke={safeColor(item.color)} strokeWidth="3"/>}
    {item.type==='polygon'&&<polygon points={safePoints(item.points||'0,0; 100,0; 70,80; 0,70')} fill="transparent" stroke={safeColor(item.color)} strokeWidth="3"/>}
    {item.type==='axes'&&<g stroke={safeColor(item.color)} strokeWidth="2"><path d={`M0 ${item.h}H${item.w} M0 ${item.h}V0`} markerEnd={`url(#${marker})`}/><text x={item.w-12} y={item.h-8} fill={safeColor(item.color)} stroke="none">x</text><text x="6" y="14" fill={safeColor(item.color)} stroke="none">y</text></g>}
    {item.type==='grid'&&<g stroke={safeColor(item.color)} strokeOpacity=".55" strokeWidth="1">{Array.from({length:Math.max(2,Math.min(20,Math.floor(item.w/20)))},(_,n)=><line key={`v${n}`} x1={n*20} y1="0" x2={n*20} y2={item.h}/>)}{Array.from({length:Math.max(2,Math.min(15,Math.floor(item.h/20)))},(_,n)=><line key={`h${n}`} x1="0" y1={n*20} x2={item.w} y2={n*20}/>)}</g>}
    {item.type==='text'&&<text x="0" y="0" fill={safeColor(item.color)} fontSize="20" fontWeight="600">{item.label||'برچسب'}</text>}
    {item.label&&item.type!=='text'&&item.type!=='axes'&&<text x="0" y={item.h+20} fill={safeColor(item.color)} fontSize="16">{item.label}</text>}
  </g>)}</svg>;
}
