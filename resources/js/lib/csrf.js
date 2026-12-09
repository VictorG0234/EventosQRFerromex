export function xsrfHeaders() {
    const cookie = document.cookie.split(';').map((item) => item.trim())
        .find((item) => item.startsWith('XSRF-TOKEN='));
    if (!cookie) {
        throw new Error('No se encontró el token de seguridad. Recarga la página e inicia sesión de nuevo.');
    }

    return { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) };
}
