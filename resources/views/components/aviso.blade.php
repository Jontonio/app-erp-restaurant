@if (session('aviso'))
    <p class="aviso aviso-exito" role="status"><x-icono nombre="exito" class="mt-0.5" /> <span>{{ session('aviso') }}</span></p>
@endif
