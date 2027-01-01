@extends('layouts.main')

@section('content')
<x-auth.shell heading="Members' log in" description="Log in to the members' area of Crockenhill Baptist Church">
    <livewire:auth.login />
</x-auth.shell>
@endsection
