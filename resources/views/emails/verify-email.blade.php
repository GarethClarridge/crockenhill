<x-mail::message>
# Confirm your email address

Press the button to confirm this address for your members' account on the church website.

<x-mail::button :url="$url">
Confirm my address
</x-mail::button>

The link works for {{ $minutes }} minutes. If it has run out, log in and ask for a new one.

If you didn't sign up, you can ignore this email.

<x-slot:subcopy>
Button not working? Copy this address into your web browser:<br>
<span class="break-all">{{ $url }}</span>
</x-slot:subcopy>
</x-mail::message>
