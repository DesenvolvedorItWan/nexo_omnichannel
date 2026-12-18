// Monta uma mensagem local para revisão. O envio fica no cliente de e-mail da equipe.
export async function prepararEmail(destinos:string[],protocolo:string,arquivo:string){
 if(!/^\/api\/(media|audio)\/[\w.-]+$/.test(arquivo)||!destinos.length||
    destinos.some(d=>!/^[^\s<>,;@]+@[^\s<>,;@]+$/.test(d)))throw Error('Confira os destinatários do serviço.')
 const response=await fetch(arquivo,{cache:'no-store',redirect:'error'})
 if(!response.ok)throw Error('Você não tem acesso ao anexo ou o arquivo está indisponível.')
 const bytes=new Uint8Array(await response.arrayBuffer())
 if(!bytes.length||bytes.length>16*1024*1024)throw Error('Use um anexo de até 16 MB.')
 const original=arquivo.split('/').pop()!
 const ref=protocolo.replace(/[^a-zA-Z0-9-]/g,'')
 const boundary='nexo_'+crypto.getRandomValues(new Uint32Array(4)).join('')
 const linhas=[
  'X-Unsent: 1','To: '+destinos.join(', '),'Subject: Atendimento '+ref,'MIME-Version: 1.0',
  'Content-Type: multipart/mixed; boundary="'+boundary+'"','','--'+boundary,
  'Content-Type: text/plain; charset=UTF-8','','Segue o arquivo do atendimento '+ref+'.','','--'+boundary,
  'Content-Type: application/octet-stream; name="'+original+'"','Content-Disposition: attachment; filename="'+original+'"',
  'Content-Transfer-Encoding: base64',''
 ]
 for(let i=0;i<bytes.length;i+=57)linhas.push(btoa(String.fromCharCode(...bytes.subarray(i,i+57))))
 linhas.push('--'+boundary+'--','')
 const link=document.createElement('a')
 link.href=URL.createObjectURL(new Blob([linhas.join('\r\n')],{type:'message/rfc822'}))
 link.download='Atendimento-'+ref+'.eml'
 link.click()
 setTimeout(()=>URL.revokeObjectURL(link.href),10000)
}
