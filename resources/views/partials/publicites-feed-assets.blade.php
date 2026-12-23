{{-- CSS, script et suivi du carrousel de pubs. Chargés avec la page même si la liste
     n'affiche encore aucune pub : les scripts insérés ensuite en AJAX ne s'exécutent pas. --}}
@once
<link rel="stylesheet" href="{{ asset('css/promo-feed.css') }}">
<script src="{{ asset('assets/promo/promo-feed.js') }}" defer></script>
<script>
    if (typeof trackPubliciteView !== 'function') {
        function trackPubliciteView(publiciteId) {
            const token = document.querySelector('meta[name="csrf-token"]')?.content;
            if (!token) return;
            fetch(`/spotlight/${publiciteId}/view`, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': token, 'Content-Type': 'application/json' }
            }).catch(() => {});
        }
    }
    if (typeof trackPubliciteClick !== 'function') {
        function trackPubliciteClick(publiciteId) {
            const token = document.querySelector('meta[name="csrf-token"]')?.content;
            if (!token) return;
            fetch(`/spotlight/${publiciteId}/click`, {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': token, 'Content-Type': 'application/json' }
            }).catch(() => {});
        }
    }
    // Suivi du clic sans bloquer la navigation. Une seule fois : ce script est
    // réexécuté quand la navigation interne remplace le contenu de la page.
    if (!window.promoClickTracking) {
        window.promoClickTracking = true;
        document.addEventListener('click', function (e) {
            const id = e.target.closest?.('[data-promo-link][data-promo-id]')?.getAttribute('data-promo-id');
            if (id) trackPubliciteClick(id);
        }, true);
    }
</script>
@endonce
