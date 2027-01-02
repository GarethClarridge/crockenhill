<?php

return [
    'name' => 'Crockenhill Baptist Church',
    'description' => 'An independent evangelical church in Crockenhill, Kent. Worshipping God, strengthening believers, and proclaiming Jesus Christ to all.',
    'phone' => '+44-1322-663995',
    'phone_display' => '01322 663995',
    'email_admin' => 'admin@crockenhill.org',
    'email_public' => 'pastor@crockenhill.org',
    'charity_number' => '1199873',
    'address' => [
        'street' => 'Eynsford Road',
        'locality' => 'Crockenhill',
        'region' => 'Kent',
        'postal_code' => 'BR8 8JS',
        'country' => 'GB',
    ],
    'geo' => [
        'latitude' => '51.38349261524606',
        'longitude' => '0.16404725602797054',
    ],
    'social' => [
        'facebook' => 'https://www.facebook.com/pages/Crockenhill-Baptist-Church/487590057946905',
        'youtube' => 'https://www.youtube.com/@crockenhillbaptistchurch9727/streams',
    ],
    // The calendar supplies the times of a slot with a `meeting`. These are used when it has none.
    'opening_hours' => [
        'sunday' => [
            [
                'opens' => '10:30',
                'closes' => '12:00',
                'description' => 'Sunday Morning Service',
                'meeting' => 'sunday-mornings',
            ],
            [
                'opens' => '18:00',
                'closes' => '19:15',
                'description' => 'Sunday Evening Service',
                'meeting' => 'sunday-evenings',
            ],
        ],
    ],
    'talks' => [
        // Sermons are always public; list further talk types (e.g. childrens_talk) to
        // release them beyond verified members.
        'public_types' => explode(',', (string) env('PUBLIC_TALK_TYPES', 'sermon')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Members' area
    |--------------------------------------------------------------------------
    |
    | When `list_required` is true, the members' area and the admin pages open
    | only to accounts whose confirmed address is on the members' list, and the
    | sign-up links are shown. Keep it false until the list has been filled in at
    | /admin/member-list: until then, any confirmed address is let in, as before.
    |
    */
    'members' => [
        'list_required' => (bool) env('MEMBERS_LIST_REQUIRED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authenticated service history
    |--------------------------------------------------------------------------
    |
    | `public_from` is the earliest service date released to church
    | members. The name and environment variable are retained for compatibility.
    | Services before this date remain held; null disables the archive.
    |
    | This date never grants anonymous access. Service pages, archive links and
    | song recordings require login regardless of era, and services are excluded
    | from the sitemap. Songs remain authenticated-only after any era release.
    |
    | Sermon pages, podcast feeds and sermon sitemap URLs remain governed by
    | their own publication state and exposure rules, independently of this date.
    |
    */
    'services' => [
        'public_from' => env('CHURCH_SERVICES_PUBLIC_FROM'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Historic corpus size
    |--------------------------------------------------------------------------
    |
    | The number of services the approved corpus manifest covers. The §9.4.6
    | review-load gate reconciles the staged and projected counts against it, so
    | that an empty proposal census cannot be mistaken for a converged one when
    | the truth is that nothing has been staged yet.
    |
    | Null means no corpus has been approved, and the gate refuses to pass.
    |
    | This scalar is now a *fallback*. It has no producer — in practice it was
    | set from what a previous run happened to stage, which let the census grade
    | its own homework — so `expectation` below supersedes it whenever supplied,
    | and the gate stops enforcing the count comparison when it is.
    |
    */
    'historic_corpus' => [
        'expected_services' => env('HISTORIC_CORPUS_EXPECTED_SERVICES'),

        // A hash-verified, per-source-item membership artifact. The census gate
        // refuses to certify a historic corpus without it.
        'membership' => null,

        /*
        | The manifest-derived statement of what the approved corpus contains,
        | produced by `oos:generate-corpus-expectation`. Membership certification
        | proves that everything in a declared set staged correctly, but its only
        | producer reads that set out of the staged database, so an approved entry
        | that held rather than imported is absent from both sides and no check
        | can notice. This is the other direction — approved entries and
        | identities that did *not* stage, and staged identities no approved entry
        | explains (F1).
        |
        | One artifact per declared source kind: each is a hash-locked derivation
        | of exactly one approved curation manifest, and there is one manifest per
        | lane. A list of them is expected; a bare artifact is read as a one-lane
        | set.
        |
        | Null means unsupplied, which the gate refuses for the same reason it
        | refuses an unset corpus size.
        */
        'expectation' => null,

        /*
        | Which source kinds the §9.4 proposal census claims to cover, as a
        | comma-separated list of `ChurchServiceSource` values ("email,openlp").
        |
        | The census gate previously reconciled only the *number* of staged
        | services, which cannot distinguish an Email-only corpus from one that
        | also carries OpenLP evidence. Email staging is drive-free and OpenLP
        | staging is not, so that difference is the normal state of this work,
        | not an edge case — and §9.4.2's Email x OpenLP population is precisely
        | what an Email-only run has not generated.
        |
        | Null means undeclared, which the gate refuses. It is not read as "all
        | kinds" or "no requirement", for the same reason an unset corpus size is
        | not read as approval: the absence of a decision is not a decision. An
        | unrecognised kind is treated as undeclared rather than dropped, so a
        | typo cannot quietly narrow the requirement.
        */
        'census_source_kinds' => env('HISTORIC_CORPUS_CENSUS_SOURCE_KINDS'),

        /*
        | The approved G8 production-import operation identifier.
        |
        | The plan forbids canonical historic imports against production until
        | G8. That prohibition used to live only in the plan's prose, which made
        | it simultaneously unenforceable and over-broad: nothing stopped an
        | operator pointing `--import` at production, while a literal reading
        | also blocked the *local* evidence staging §13.5 steps 3-4 require —
        | and local staging is the only route to G5.
        |
        | So the scope is now mechanical. Outside production the guard is
        | silent, because a rehearsal database is where this work belongs. In
        | production it fails closed until this points at a signed approval
        | artifact bound to the persisted operation, resolved target, release,
        | exact commands, freeze, roles, thresholds and monitoring.
        |
        | Null means production imports are unapproved. That is the correct
        | resting state; set it only for the duration of an approved window.
        */
        'production_import_approval' => env('HISTORIC_IMPORT_PRODUCTION_APPROVAL'),

        /*
        | The stable production resource anchors, canonical-hashed and carrying
        | no credentials. Read them off the production host with
        | `historic-import:prepare-operation --anchors`.
        |
        | Only the database anchor triggers production controls (HIR-D2): local
        | dev's public sermon disk resolves to the production bucket, so an
        | OR-ed storage anchor would classify a developer machine as production
        | and refuse the rehearsal. The storage anchor is recorded so the
        | operator diagnostic and the release object-store boundary can see it.
        |
        | `@@server_uuid` is regenerated when a data directory is reinitialised,
        | so a managed-database rebuild changes the database anchor. That fails
        | closed, which is safe — but re-record it *before* a window rather than
        | discovering it during one.
        */
        'production_database_anchor' => env('HISTORIC_IMPORT_PRODUCTION_DATABASE_ANCHOR'),
        'production_storage_anchor' => env('HISTORIC_IMPORT_PRODUCTION_STORAGE_ANCHOR'),

        /*
        | Plan §4.2.1. Because HIR-D2 demoted the storage anchor, only the
        | database anchor arms the production guard — so a local process aimed
        | at the production *bucket* is not refused by it. HistoricReleaseDestinationGuard
        | refuses that write instead, and this is the separately named override
        | that accepts it deliberately.
        |
        | Separate from the import approval and the release authorisation on
        | purpose: nothing that authorises the rest of the operation may switch
        | this off as a side effect.
        */
        'allow_non_production_release_destination' => filter_var(
            env('HISTORIC_IMPORT_ALLOW_NON_PRODUCTION_RELEASE_DESTINATION', false),
            FILTER_VALIDATE_BOOLEAN,
        ),

        /*
        | Superseded by the two anchors above and read only to refuse. This key
        | compared the whole operation fingerprint, so a newer release or one
        | extra migration silently disarmed the production guard. Leaving it set
        | is now a fail-closed configuration error rather than a no-op.
        */
        'production_target_fingerprint' => env('HISTORIC_IMPORT_PRODUCTION_TARGET_FINGERPRINT'),
    ],
];
