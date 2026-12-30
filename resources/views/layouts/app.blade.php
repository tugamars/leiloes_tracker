<!doctype html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>@yield('title', 'Pesquisa') · Arquivo de Leilões</title>
    @vite('resources/js/app.js')
</head>
<body>
<a class="skip" href="#conteudo">Saltar para o conteúdo</a>
@auth
    <div class="shell">
        <aside class="rail">
            <a class="brand" href="{{ route('dashboard') }}"><span class="brand-mark" aria-hidden="true"></span><span>Arquivo de<br>Leilões</span></a>
            <nav aria-label="Navegação principal">
                <a href="{{ route('dashboard') }}" @if(request()->routeIs('dashboard')) aria-current="page" @endif>Dashboard</a>
                <a href="{{ route('events.index') }}" @if(request()->routeIs('events.*', 'properties.*')) aria-current="page" @endif>Pesquisa</a>
                <a href="{{ route('analytics') }}" @if(request()->routeIs('analytics')) aria-current="page" @endif>Análise</a>
                @if(Route::has('exports.index'))
                    <a href="{{ route('exports.index') }}" @if(request()->routeIs('exports.*')) aria-current="page" @endif>Exportações</a>
                @endif
                @can('admin')
                    <a href="{{ route('admin.index') }}" @if(request()->routeIs('admin.*')) aria-current="page" @endif>Administração</a>
                @endcan
            </nav>
            <form method="post" action="{{ route('logout') }}" class="account">
                @csrf
                <span>{{ auth()->user()->name }}</span>
                <button type="submit">Terminar sessão</button>
            </form>
        </aside>
        <main class="main" id="conteudo" tabindex="-1">
            @include('layouts.feedback')
            @yield('content')
        </main>
    </div>
@else
    <main class="guest" id="conteudo" tabindex="-1">
        @include('layouts.feedback')
        @yield('content')
    </main>
@endauth
</body>
</html>
