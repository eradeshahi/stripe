{{-- Physical alignment helpers that flip with the page direction (dompdf has no logical text-align values). --}}
.s { text-align: {{ \App\Billing\Support\Locale::isPersian() ? 'right' : 'left' }}; }
.e { text-align: {{ \App\Billing\Support\Locale::isPersian() ? 'left' : 'right' }}; }
