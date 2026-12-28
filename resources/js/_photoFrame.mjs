// El recorrido incluye todo el recorte de la foto, incluso con una foto
// vertical en una pantalla panorámica. El pequeño aumento permite mover ambos ejes.
export function photoFrame(width, height, photoWidth, photoHeight, zoom = 1.08) {
  const scale = zoom * Math.max(width / photoWidth, height / photoHeight);
  const w = Math.ceil(photoWidth * scale);
  const h = Math.ceil(photoHeight * scale);
  return { width: w, height: h, dx: w - width, dy: h - height };
}

const clamp = value => Math.max(0, Math.min(1, value));
// Alcanzar el borde de la imagen antes de que el ratón salga del visor.
export const pointerRatio = (value, size) => clamp((value / size - .04) / .92);
