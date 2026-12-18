export const numberOf=(s:string)=>/^AT-[a-f0-9]+$/i.test(s)?BigInt('0x'+s.slice(3)).toString():s
