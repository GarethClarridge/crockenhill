<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Models\Preacher;
use App\Services\Preacher\SpeakerNameMentionResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Written names reach the preacher list in forms it does not hold: "John Summers" for the
 * preacher "Jon Summers", "Wes McNabb" for "Wesley Mcnabb", "Peter Claridge" for "Peter
 * Clarridge" (video plan §4.1f W12 step 5).
 *
 * The resolver stays read-only and conservative: a curated list of first-name variants, and a
 * one-character surname slip accepted only when it names exactly one preacher. A wrong match
 * cannot name anyone, because the naming rule also needs the voice to agree.
 */
class SpeakerNameVariantResolutionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_spelling_variant_of_a_first_name_resolves_to_the_preacher(): void
    {
        $jon = Preacher::factory()->create(['name' => 'Jon Summers']);

        $result = $this->resolver()->preacher('John Summers');

        $this->assertSame('variant_name', $result['resolution']);
        $this->assertSame($jon->id, $result['preacher_id']);
    }

    #[Test]
    public function the_exact_spelling_is_still_a_full_name(): void
    {
        $jon = Preacher::factory()->create(['name' => 'Jon Summers']);

        $result = $this->resolver()->preacher('Jon Summers');

        $this->assertSame('full_name', $result['resolution']);
        $this->assertSame($jon->id, $result['preacher_id']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function variants(): array
    {
        return [
            'nickname to formal' => ['Wes McNabb', 'Wesley Mcnabb'],
            'formal to nickname' => ['Stephen Marchant', 'Steve Marchant'],
            'Steven spelling' => ['Steven Jones', 'Stephen Jones'],
            'Dave and David' => ['Dave Smith', 'David Smith'],
            'Jeff and Geoff' => ['Jeff Laws', 'Geoff Laws'],
            'Ollie and Oliver' => ['Ollie Gay', 'Oliver Gay'],
            'Tim and Timothy' => ['Tim Whitton', 'Timothy Whitton'],
            'Phil and Philip' => ['Phil Endersby', 'Philip Endersby'],
        ];
    }

    #[Test]
    #[DataProvider('variants')]
    public function the_curated_first_name_variants_resolve(string $spoken, string $preacherName): void
    {
        $preacher = Preacher::factory()->create(['name' => $preacherName]);

        $result = $this->resolver()->preacher($spoken);

        $this->assertSame($preacher->id, $result['preacher_id'], "{$spoken} should resolve to {$preacherName}");
        $this->assertSame('variant_name', $result['resolution']);
    }

    /**
     * "Dave" is a bare first name. Dave and David are one name, so every David and Dave is a
     * candidate, and the voice is left to choose between them.
     */
    #[Test]
    public function a_bare_nickname_is_ambiguous_across_every_form_of_the_name(): void
    {
        $williams = Preacher::factory()->create(['name' => 'David Williams']);
        $fortune = Preacher::factory()->create(['name' => 'David Fortune']);
        $mancherscheid = Preacher::factory()->create(['name' => 'Dave Mancherscheid']);

        $result = $this->resolver()->preacher('Dave');

        $this->assertSame('ambiguous', $result['resolution']);
        $this->assertNull($result['preacher_id']);
        $this->assertEqualsCanonicalizing([$williams->id, $fortune->id, $mancherscheid->id], $result['candidate_preacher_ids']);
    }

    #[Test]
    public function a_one_character_surname_slip_resolves_when_it_names_one_preacher(): void
    {
        $peter = Preacher::factory()->create(['name' => 'Peter Clarridge']);

        $result = $this->resolver()->preacher('Peter Claridge');

        $this->assertSame('variant_name', $result['resolution']);
        $this->assertSame($peter->id, $result['preacher_id']);
    }

    #[Test]
    public function a_surname_slip_that_fits_two_preachers_stays_unresolved(): void
    {
        Preacher::factory()->create(['name' => 'Peter Clarridge']);
        Preacher::factory()->create(['name' => 'Peter Claridgo']);

        $result = $this->resolver()->preacher('Peter Claridge');

        $this->assertSame('unresolved', $result['resolution']);
        $this->assertNull($result['preacher_id']);
    }

    /**
     * A short surname differs by one letter between unrelated people.
     */
    #[Test]
    public function a_short_surname_is_never_treated_as_a_slip(): void
    {
        Preacher::factory()->create(['name' => 'Peter Guy']);

        $this->assertSame('unresolved', $this->resolver()->preacher('Peter Gay')['resolution']);
    }

    /**
     * The surname is what separates people who share a first name. "Ollie Land" is not Oliver
     * Gay, and "Andrew Wilson" is not Andy Banton, whatever the list says about the first name.
     */
    #[Test]
    public function a_different_surname_keeps_people_apart_whatever_their_first_names(): void
    {
        Preacher::factory()->create(['name' => 'Oliver Gay']);
        Preacher::factory()->create(['name' => 'Andy Banton']);

        $this->assertSame('unresolved', $this->resolver()->preacher('Ollie Land')['resolution']);
        $this->assertSame('unresolved', $this->resolver()->preacher('Andrew Wilson')['resolution']);
    }

    #[Test]
    public function the_same_surname_makes_a_nickname_the_same_person(): void
    {
        $oliver = Preacher::factory()->create(['name' => 'Oliver Gay']);
        $andy = Preacher::factory()->create(['name' => 'Andy Banton']);

        $this->assertSame($oliver->id, $this->resolver()->preacher('Ollie Gay')['preacher_id']);
        $this->assertSame($oliver->id, $this->resolver()->preacher('Olly Gay')['preacher_id']);
        $this->assertSame($andy->id, $this->resolver()->preacher('Andrew Banton')['preacher_id']);
    }

    /**
     * A bare first name is the one place a variant can mislead: "Andrew" now fits every Andy.
     * It resolves to candidates, never to one person it cannot know, and the voice chooses.
     */
    #[Test]
    public function a_bare_first_name_offers_every_form_of_it_as_candidates(): void
    {
        $banton = Preacher::factory()->create(['name' => 'Andy Banton']);
        $laws = Preacher::factory()->create(['name' => 'Andy Laws']);

        $result = $this->resolver()->preacher('Andrew');

        $this->assertSame('ambiguous', $result['resolution']);
        $this->assertEqualsCanonicalizing([$banton->id, $laws->id], $result['candidate_preacher_ids']);
    }

    #[Test]
    public function the_variant_list_comes_from_configuration(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Zedekiah Whitton']);

        $this->assertSame('unresolved', $this->resolver()->preacher('Zed Whitton')['resolution']);

        config(['media-processing.preacher.first_name_variants' => [['zed', 'zedekiah']]]);

        $this->assertSame($preacher->id, $this->resolver()->preacher('Zed Whitton')['preacher_id']);
    }

    private function resolver(): SpeakerNameMentionResolver
    {
        return new SpeakerNameMentionResolver;
    }
}
