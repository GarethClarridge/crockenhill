@extends('layouts.main')

@section('content')
<x-auth.shell heading="Members' sign-up" description="Sign up for the members' area of Crockenhill Baptist Church">
    <livewire:auth.register />
</x-auth.shell>
@endsection
