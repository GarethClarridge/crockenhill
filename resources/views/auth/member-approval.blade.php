@extends('layouts.main')

@section('content')
<x-auth.shell heading="Members only" description="Ask for access to the members' area">
    <livewire:auth.member-approval />
</x-auth.shell>
@endsection
