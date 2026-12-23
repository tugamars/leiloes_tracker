@extends('layouts.app')
@section('title', 'Entrar')
@section('content')
<div class="login-panel">
    <div class="brand"><span class="brand-mark" aria-hidden="true"></span><span>Arquivo de Leilões</span></div>
    <h1>Entrar</h1>
    <form method="post" action="{{ route('login.store') }}" class="stack">
        @csrf
        <label>Email <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required autofocus></label>
        <label>Palavra-passe <input type="password" name="password" autocomplete="current-password" maxlength="72" required></label>
        <button class="button" type="submit">Iniciar sessão</button>
    </form>
</div>
@endsection
