export const CABECALHO_UNIDADE = 'x-nexo-unidade';
export const CHAVE_UNIDADE_DA_ABA = 'nexo-unidade-da-aba';
type Armazem = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>;

function armazem(): Armazem | null {
  try {
    return window.sessionStorage;
  } catch {
    return null;
  }
}

export function unidadeDaAba(guardado: Armazem | null = armazem()): string {
  try {
    return guardado?.getItem(CHAVE_UNIDADE_DA_ABA) || '';
  } catch {
    return '';
  }
}

export function guardarUnidadeDaAba(id: string | null | undefined, guardado: Armazem | null = armazem()) {
  try {
    if (id) guardado?.setItem(CHAVE_UNIDADE_DA_ABA, id);
    else guardado?.removeItem(CHAVE_UNIDADE_DA_ABA);
  } catch {}
}

/** Pedido do próprio NEXO para a API (não vale para sites de fora nem para arquivos da tela). */
export function ehPedidoDaApi(url: string, origem: string): boolean {
  try {
    const u = new URL(url, origem);
    return u.origin === origem && u.pathname.startsWith('/api/');
  } catch {
    return false;
  }
}

export function instalarUnidadeDaAba(){
  const original=window.fetch.bind(window)
  let leaving=false
  window.fetch=async(input,init)=>{
    const id=unidadeDaAba()
    const url=input instanceof Request?input.url:String(input)
    if(!ehPedidoDaApi(url,location.origin))return original(input,init)
    if(id){
      const headers=new Headers(init?.headers??(input instanceof Request?input.headers:undefined))
      headers.set(CABECALHO_UNIDADE,id)
      init={...init,headers}
    }
    const response=await original(input,init)
    if(!leaving && response.status===401 && response.headers.get('X-Nexo-Session')==='ended'){
      leaving=true
      guardarUnidadeDaAba(null)
      location.replace('/')
    }
    return response
  }
}
