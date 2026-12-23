/**
 * Reduce una foto antes de subirla: las del celular pesan varios MB y tardarían en
 * cargar en las tabletas. El navegador respeta la orientación con que se tomó.
 */
export async function reducirFoto(archivo, lado = 800) {
    const imagen = await createImageBitmap(archivo, { imageOrientation: 'from-image' });
    const escala = Math.min(1, lado / Math.max(imagen.width, imagen.height));

    const lienzo = document.createElement('canvas');
    lienzo.width = Math.max(1, Math.round(imagen.width * escala));
    lienzo.height = Math.max(1, Math.round(imagen.height * escala));

    const contexto = lienzo.getContext('2d');
    // JPEG no tiene transparencia: sin esto, el fondo de un PNG saldría negro.
    contexto.fillStyle = '#fff';
    contexto.fillRect(0, 0, lienzo.width, lienzo.height);
    contexto.drawImage(imagen, 0, 0, lienzo.width, lienzo.height);
    imagen.close();

    const blob = await new Promise((resolver) => lienzo.toBlob(resolver, 'image/jpeg', 0.82));

    return new File([blob], 'foto.jpg', { type: 'image/jpeg' });
}
