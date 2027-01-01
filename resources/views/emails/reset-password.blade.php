<x-mail::message>
# Choose a new password

Somebody asked to reset the password for your account on the church website. If that was you, press the button to choose a new one.

<x-mail::button :url="$url">
Choose a new password
</x-mail::button>

The link works for {{ $minutes }} minutes.

If it wasn't you, you can ignore this email. Your password stays the same.

<x-slot:subcopy>
Button not working? Copy this address into your web browser:<br>
<span class="break-all">{{ $url }}</span>
</x-slot:subcopy>
</x-mail::message>
