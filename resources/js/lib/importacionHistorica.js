// Reglas de la importación histórica (lógica pura, sin efectos).
// Banco Caja es la fuente obligatoria; órdenes es opcional.
export const CONFIRMACION = 'CONFIRMAR IMPORTACIÓN HISTÓRICA';

export const puedeAnalizar = ({ banco, procesando }) => (typeof File !== 'undefined' && banco instanceof File) && !procesando;
