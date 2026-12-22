import type {LucideIcon} from 'lucide-react'
import type {ReactNode} from 'react'

export function DeskHeading({icon:Icon,title,hint,children}:{icon:LucideIcon;title:string;hint:string;children?:ReactNode}){
 return <header className="it-heading"><span className="it-symbol"><Icon size={22}/></span><div><h2>{title}</h2><small>{hint}</small></div>{children}</header>
}
export function EmptyPanel({icon:Icon,title,children}:{icon:LucideIcon;title:string;children:ReactNode}){
 return <div className="it-empty"><span className="it-symbol"><Icon size={25}/></span><strong>{title}</strong><span>{children}</span></div>
}
export function Initials({name}:{name:string}){
 const words=name.replace(/\(.*?\)/g,'').trim().split(/\s+/)
 return <span aria-hidden="true" className="it-face" data-tone={(name.charCodeAt(0)||0)%4}>{(words[0].slice(0,1)+(words.length>1?words[words.length-1].slice(0,1):'')).toUpperCase()}</span>
}

export function IconAction({icon:Icon,label,onClick,disabled}:{icon:LucideIcon;label:string;onClick:()=>void;disabled?:boolean}){
 return <button className="nx-icon-action" type="button" aria-label={label} title={label} disabled={disabled} onClick={onClick}>
  <Icon size={16} aria-hidden="true"/>
 </button>
}
