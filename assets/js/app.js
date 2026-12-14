// Tampilkan / sembunyikan password di halaman login
function togglePw() {
    var el = document.getElementById('password');
    if (!el) return;
    el.type = el.type === 'password' ? 'text' : 'password';
}

// Konfirmasi untuk form/tautan berbahaya: <form data-confirm="Pesan ...">
document.addEventListener('submit', function (ev) {
    var msg = ev.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) {
        ev.preventDefault();
    }
});

// Alert otomatis hilang setelah beberapa detik (kecuali bahaya)
window.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.alert-success').forEach(function (a) {
        setTimeout(function () { a.style.display = 'none'; }, 6000);
    });
});

// Pratinjau nama berkas pada unggah foto
document.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t && t.matches && t.matches('input[type=file][data-preview]')) {
        var out = document.getElementById(t.getAttribute('data-preview'));
        if (out) {
            out.textContent = t.files.length + ' berkas dipilih';
        }
    }
});


// Penghitung mundur sesi: <span data-hitung="sisa|mulai" data-detik="N" data-awalan="Sisa ">
(function () {
    function fmt(n) {
        var h = Math.floor(n / 3600), m = Math.floor((n % 3600) / 60), d = n % 60;
        return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m + ':' + (d < 10 ? '0' : '') + d;
    }
    window.addEventListener('DOMContentLoaded', function () {
        var els = document.querySelectorAll('[data-hitung]');
        if (!els.length) { return; }
        var t0 = Date.now(), selesai = false;
        setInterval(function () {
            var lewat = Math.floor((Date.now() - t0) / 1000);
            els.forEach(function (el) {
                var base = parseInt(el.getAttribute('data-detik'), 10) || 0;
                var sisa = Math.max(0, base - lewat);
                el.textContent = (el.getAttribute('data-awalan') || '') + fmt(sisa);
                el.classList.toggle('akhir', el.getAttribute('data-hitung') === 'sisa' && sisa <= 300);
                if (sisa === 0 && base > 0 && !selesai) {
                    selesai = true;
                    setTimeout(function () { window.location.reload(); }, 1500); // status sesi berganti
                }
            });
        }, 1000);
    });
})();
