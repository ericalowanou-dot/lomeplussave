/**
 * Photos HEIC/HEIF (iPhone, certains Samsung) : converties en JPG dès leur choix, car la
 * plupart des navigateurs ne savent pas les afficher et le serveur ne sait pas les lire.
 *
 * Le script intercepte le « change » de tous les champs fichier de la page, remplace les
 * photos puis relance l'évènement : les formulaires n'ont rien de particulier à faire.
 * La bibliothèque heic-to (3 Mo) n'est chargée que si le navigateur ne lit pas le HEIC.
 */
(function () {
    'use strict';

    const LIBRARY = new URL('heic-to.js', document.currentScript.src).href;
    const MAX_DIM = 1600;
    const QUALITY = 0.8;
    let library = null;
    let pending = 0;
    let notice = null;

    const isHeic = (file) => /\.(heic|heif)$/i.test(file.name || '') || /^image\/hei[cf]/i.test(file.type || '');

    function notify(text, isError) {
        if (!notice) {
            notice = document.createElement('div');
            notice.setAttribute('role', 'status');
            notice.style.cssText = 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:99999;max-width:90vw;'
                + 'padding:12px 18px;border-radius:10px;color:#fff;font:15px/1.4 system-ui,sans-serif;box-shadow:0 6px 24px rgba(0,0,0,.3)';
            document.body.appendChild(notice);
        }
        clearTimeout(notice.timer);
        notice.textContent = text;
        notice.style.background = isError ? '#b42318' : '#1f2937';
        notice.hidden = !text;
        if (isError) notice.timer = setTimeout(() => { notice.hidden = true; }, 9000);
    }

    function loadLibrary() {
        library = library || new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = LIBRARY;
            script.onload = () => resolve(window.HeicTo);
            script.onerror = () => { library = null; reject(new Error('Conversion indisponible')); };
            document.head.appendChild(script);
        });
        return library;
    }

    /** Safari lit le HEIC lui-même ; ailleurs l'image est refusée et on passe par la bibliothèque. */
    function readImage(blob) {
        return new Promise((resolve, reject) => {
            const url = URL.createObjectURL(blob);
            const image = new Image();
            image.onload = () => { URL.revokeObjectURL(url); resolve(image); };
            image.onerror = () => { URL.revokeObjectURL(url); reject(new Error('Image illisible')); };
            image.src = url;
        });
    }

    async function toJpeg(file) {
        let source;
        try {
            source = await readImage(file);
        } catch (e) {
            const heicTo = await loadLibrary();
            source = await heicTo({ blob: file, type: 'bitmap' });
        }

        const scale = Math.min(1, MAX_DIM / Math.max(source.width, source.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(source.width * scale));
        canvas.height = Math.max(1, Math.round(source.height * scale));
        canvas.getContext('2d').drawImage(source, 0, 0, canvas.width, canvas.height);
        if (source.close) source.close();

        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', QUALITY));
        if (!blob) throw new Error('Conversion impossible');

        const name = (file.name || 'photo').replace(/\.[^.]+$/, '') + '.jpg';
        return new File([blob], name, { type: 'image/jpeg', lastModified: Date.now() });
    }

    /** Remplace les photos HEIC par des JPG ; une photo illisible est retirée, avec un message. */
    async function convertFiles(files) {
        const result = [];
        let failed = 0;
        pending++;
        notify('Préparation de la photo iPhone…');
        try {
            for (const file of files) {
                try {
                    result.push(isHeic(file) ? await toJpeg(file) : file);
                } catch (e) {
                    console.error('Photo HEIC non convertie :', e);
                    failed++;
                }
            }
        } finally {
            pending--;
        }
        if (failed) {
            notify('Cette photo iPhone (HEIC) n\'a pas pu être lue. Choisissez-la au format JPG, ou faites-en une capture d\'écran.', true);
        } else if (!pending) {
            notify('');
        }
        return result;
    }

    document.addEventListener('change', function (event) {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || input.type !== 'file') return;

        const files = Array.from(input.files || []);
        if (!files.some(isHeic)) return;

        event.stopImmediatePropagation();
        convertFiles(files).then((converted) => {
            const transfer = new DataTransfer();
            converted.forEach((file) => transfer.items.add(file));
            input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }, true);

    // Photos déposées à la souris : même traitement, puis l'évènement est rejoué
    document.addEventListener('drop', function (event) {
        const files = Array.from((event.dataTransfer && event.dataTransfer.files) || []);
        if (!files.some(isHeic)) return;

        event.preventDefault();
        event.stopImmediatePropagation();
        const target = event.target;
        convertFiles(files).then((converted) => {
            const transfer = new DataTransfer();
            converted.forEach((file) => transfer.items.add(file));
            target.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: transfer }));
        });
    }, true);

    // Envoi pendant une conversion : la photo manquerait à l'annonce
    document.addEventListener('submit', function (event) {
        if (!pending) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        notify('La photo est encore en préparation. Réessayez dans quelques secondes.');
    }, true);
})();
