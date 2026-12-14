@push('scripts')
    <script>
        document.addEventListener('click', function(e) {
            var opener = e.target.closest('[data-modal-open]');
            if (opener) {
                var modal = document.getElementById(opener.dataset.modalOpen);
                if (modal) {
                    modal.hidden = false;
                    document.body.style.overflow = 'hidden';
                }
                return;
            }
            var overlay = e.target.closest('.modal-overlay');
            if (overlay && (e.target === overlay || e.target.closest('[data-modal-close]'))) {
                overlay.hidden = true;
                document.body.style.overflow = '';
            }
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.modal-overlay:not([hidden])').forEach(function(m) {
                    m.hidden = true;
                });
                document.body.style.overflow = '';
            }
        });
    </script>
@endpush
