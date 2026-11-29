/*
 * Lecteur de PDF intégré (règlement dans le tunnel) : les pages sont dessinées dans une zone
 * qui défile ; arrivé en bas, le composant émet « reglement-lu ». Un PDF assez court pour
 * tenir sans défiler compte comme lu. pdf.js n'est chargé qu'à l'ouverture du lecteur.
 *
 * Usage : x-data="lecteurPdf(url, dejaLu)" avec x-ref="defilement" (zone qui défile) et
 * x-ref="pages" (où dessiner), x-on:scroll="verifier()" sur la zone.
 */
const MARGE_BAS = 24;

window.lecteurPdf = (url, dejaLu = false) => ({
    lu: dejaLu,
    etat: 'chargement',

    async init() {
        try {
            const [pdfjs, { default: worker }] = await Promise.all([
                import('pdfjs-dist/legacy/build/pdf.mjs'),
                import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?url'),
            ]);
            pdfjs.GlobalWorkerOptions.workerSrc = worker;

            const pdf = await pdfjs.getDocument({ url, withCredentials: true }).promise;
            const zone = this.$refs.pages;
            const largeur = zone.clientWidth || 400;
            const densite = Math.min(window.devicePixelRatio || 1, 2);

            for (let numero = 1; numero <= pdf.numPages; numero++) {
                const page = await pdf.getPage(numero);
                const echelle = largeur / page.getViewport({ scale: 1 }).width;
                const vue = page.getViewport({ scale: echelle * densite });

                const toile = document.createElement('canvas');
                toile.width = Math.floor(vue.width);
                toile.height = Math.floor(vue.height);
                toile.className = 'block w-full rounded-xl bg-white';
                toile.setAttribute('aria-hidden', 'true');
                zone.appendChild(toile);

                await page.render({ canvasContext: toile.getContext('2d'), viewport: vue }).promise;

                if (numero === 1) {
                    this.etat = 'pret';
                }
            }

            this.$nextTick(() => this.verifier());
        } catch (erreur) {
            console.error(erreur);
            this.etat = 'erreur';
        }
    },

    verifier() {
        const zone = this.$refs.defilement;

        if (this.etat === 'pret' && zone.scrollTop + zone.clientHeight >= zone.scrollHeight - MARGE_BAS) {
            this.marquerLu();
        }
    },

    marquerLu() {
        if (this.lu) {
            return;
        }

        this.lu = true;
        this.$dispatch('reglement-lu');
    },
});
