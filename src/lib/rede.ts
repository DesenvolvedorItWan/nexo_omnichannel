// Estado da rede (empresas, unidades e a unidade aberta agora), compartilhado
// entre o seletor da barra lateral e a tela Rede.
import { useSyncExternalStore } from 'react';

import { guardarUnidadeDaAba } from './unidade-da-aba';

export type Unidade = {
  id: string;
  empresaId: string;
  nome: string;
  principal: boolean;
  cidade: string;
  uf: string;
  status: 'ativa' | 'arquivada';
};

export type Empresa = {
  id: string;
  nome: string;
  segmento: string;
  status: string;
  unidades: Unidade[];
};

export type EstadoRede = {
  carregado: boolean;
  dono: boolean;
  unidadeAtual: Unidade | null;
  empresaAtual: Omit<Empresa, 'unidades'> | null;
  empresas: Empresa[];
};

let estado: EstadoRede = { carregado: false, dono: false, unidadeAtual: null, empresaAtual: null, empresas: [] };
const ouvintes = new Set<() => void>();

function publicar(novo: EstadoRede) {
  estado = novo;
  ouvintes.forEach((f) => f());
}

export async function carregarRede(): Promise<EstadoRede> {
  const r = await fetch('/api/rede');
  if (!r.ok) throw new Error('Não foi possível carregar a rede.');
  const j = await r.json();
  // Esta aba fica nesta unidade, mesmo que outra aba troque (ver lib/unidade-da-aba).
  guardarUnidadeDaAba(j.unidadeAtual?.id);
  publicar({ carregado: true, dono: Boolean(j.dono), unidadeAtual: j.unidadeAtual, empresaAtual: j.empresaAtual, empresas: j.empresas || [] });
  return estado;
}

export function useRede(): EstadoRede {
  return useSyncExternalStore(
    (f) => {
      ouvintes.add(f);
      return () => ouvintes.delete(f);
    },
    () => estado
  );
}

export async function abrirUnidade(unidadeId: string, aba?: string) {
  const r = await fetch('/api/rede/unidade-atual', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ unidadeId }),
  });
  if (!r.ok) {
    const j = await r.json().catch(() => ({}));
    throw new Error(j.error || 'Não foi possível abrir a unidade.');
  }
  guardarUnidadeDaAba(unidadeId);
  location.assign(aba?'/?tab='+encodeURIComponent(aba):'/')
}
