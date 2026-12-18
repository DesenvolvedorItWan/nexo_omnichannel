import './admin-reports.css'
type Row=Record<string,string|number|null|undefined>
function display(v:Row[string]){
 return typeof v==='string'&&/^\d{4}-\d\d-\d\dT.*Z$/.test(v)&&Number.isFinite(Date.parse(v))?new Date(v).toLocaleString('pt-BR'):String(v??'')
}
export function csv(rows:Row[],cols:string[],name:string){
 const cell=(x:string)=>'"'+(/^[\s]*[=+@-]/.test(x)?"'":'')+x.replaceAll('"','""')+'"'
 const text=[cols,...rows.map(row=>cols.map(k=>display(row[k])))].map(r=>r.map(cell).join(';')).join('\r\n')
 const a=document.createElement('a')
 a.href=URL.createObjectURL(new Blob(['\ufeff',text],{type:'text/csv;charset=utf-8'}))
 a.download=name+'.csv'
 a.click()
 setTimeout(()=>URL.revokeObjectURL(a.href),1000)
}
