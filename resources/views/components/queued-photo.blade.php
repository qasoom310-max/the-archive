{{-- A photo the ERP serves itself (a driver's bill, a dashboard photo) inside
     a LIST. Never a plain <img src> there: every photo is a full request, and
     the host refuses more than 20 new database connections a second, so a
     list that asks for all its photos at once gets "500 server error". This
     one waits its turn (resources/js/photo-queue.js): a few at a time, the
     ones on screen first.

     wire:ignore: the script sets the picture, so a redraw must not blank it. --}}
@props(['src', 'alt' => ''])
<img src="data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==" data-photo-src="{{ $src }}" alt="{{ $alt }}"
     x-data x-init="window.queuePhoto && window.queuePhoto($el)" wire:ignore {{ $attributes }}>
