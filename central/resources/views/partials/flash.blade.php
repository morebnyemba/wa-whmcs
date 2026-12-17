{{-- Flash status and validation errors, shown at the top of a page's content. --}}
@if (session('status'))
    <div class="notice" role="status"><x-icon name="check-circle" /><div>{{ session('status') }}</div></div>
@endif
@if ($errors->any())
    <div class="alert" role="alert"><x-icon name="x-circle" />
        <div>@if ($errors->count() > 1)<strong>Please fix the following:</strong>@endif
            @foreach ($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    </div>
@endif
