<x-mail::message>
# Somebody has asked for members' access

They have signed up on the website with an address that is not on the members' list.
Check that they are a church member before you approve them.

<x-mail::button :url="route('admin.member-list')">
See who is waiting
</x-mail::button>

Thanks,<br>
{{ config('app.name') }} Website
</x-mail::message>
