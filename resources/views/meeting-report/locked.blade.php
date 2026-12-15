@extends('meeting-report.layout')

@section('content')
<div class="row justify-content-center py-5">
    <div class="col-md-7 col-lg-5">
        <form class="card card-body" method="post" action="{{ route('meeting-report.unlock', $token) }}">
            @csrf
            <h1 class="h3"><i class="ti ti-lock me-1" aria-hidden="true"></i> Informe protegido</h1>
            <p>Introduce la contraseña que te enviaron junto con el enlace.</p>
            <label for="password" class="form-label">Contraseña del informe</label>
            <input type="password" class="form-control @error('password') is-invalid @enderror" name="password"
                id="password" required maxlength="255" autocomplete="current-password">
            @error('password') <div class="invalid-feedback" role="alert">{{ $message }}</div> @enderror
            <button type="submit" class="btn btn-dark mt-3">Ver informe</button>
        </form>
    </div>
</div>
@endsection
