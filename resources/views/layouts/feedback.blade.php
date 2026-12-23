@if(session('status'))
    <div class="feedback" role="status">{{ session('status') }}</div>
@endif
@if($errors->any())
    <div class="feedback feedback-error" role="alert">
        <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </div>
@endif
