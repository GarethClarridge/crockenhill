{{-- On paper, only what is marked for it: the site's own furniture is hidden while this page is open. --}}
<style>
    @media print {
        @page { size: {{ $page }}; margin: 10mm; }
        body { background: #fff !important; }
        .site-header, .site-footer, .fixed, [data-print-hide],
        #main-content :not([data-rota-print], [data-rota-print] *, :has([data-rota-print])) { display: none !important; }
        #main-content, #main-content * { box-shadow: none !important; }
    }
</style>
