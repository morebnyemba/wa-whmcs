{{-- Settings section switcher. The sidebar lists the sections from 1024 px, so this shows on smaller screens only. --}}
<nav class="subnav hide-lg" aria-label="Settings sections">
    @foreach (['whatsapp' => ['WhatsApp', 'whatsapp'], 'installations' => ['Installations', 'server'], 'rules' => ['Rules', 'zap'], 'templates' => ['Templates', 'file-text'], 'admins' => ['Admins', 'users']] as $key => [$label, $icon])
        <a href="{{ route('settings.'.$key) }}" @if ($section === $key) aria-current="page" @endif><x-icon :name="$icon" /> {{ $label }}</a>
    @endforeach
</nav>
