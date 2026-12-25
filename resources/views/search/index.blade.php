@extends('layouts.main')

@section('content')
<x-page.shell
    :heading="$heading"
    :description="$description"
    :canonical="$canonical_url"
    :show-toolbar="false"
>
    <livewire:search-site />
</x-page.shell>
@endsection
