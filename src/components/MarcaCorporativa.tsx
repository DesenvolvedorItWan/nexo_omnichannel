import React from 'react';

/** Marca do produto; não representa a empresa/unidade que está aberta. */
export function NexoLogo({
  size = 42, onClick, title = 'ITWAN', className = '',
}: {
  size?: number; onClick?: () => void; title?: string; className?: string; hero?: boolean;
}) {
  const marca = (
    <img src="/itwan.svg" alt="" style={{width: Math.min(size * 4.75, 220), maxWidth:'100%', height:'auto'}} />
  );
  return onClick
    ? <button type="button" className={`corp-marca ${className}`} title={title} aria-label={title} onClick={onClick}>{marca}</button>
    : <span className={`corp-marca ${className}`} role="img" aria-label={title} title={title}>{marca}</span>;
}

export function EmpresasContempladas() {
  return (
    <section className="corp-empresas" aria-label="Empresas contempladas">
      <p>Empresas contempladas</p>
      <ul><li>MMI</li><li>Leal Moreira</li></ul>
    </section>
  );
}

export function AssinaturaFornecedor() {
  return <span className="corp-fornecedor">Desenvolvido pela <strong>ITWAN</strong></span>;
}
