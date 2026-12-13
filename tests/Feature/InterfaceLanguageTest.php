<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

final class InterfaceLanguageTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    public function test_publisher_can_switch_the_console_to_arabic_and_back(): void
    {
        $this->seedIdentity();
        $user = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'Nile Publishing'), RoleName::PublisherAdmin);
        $this->makePublisherFor($user);

        $english = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('lang="en" dir="ltr"', $english);
        $this->assertStringContainsString('lang="ar" title="Language">العربية</button>', $english);

        $this->from(route('dashboard'))->post(route('account.language'), ['locale' => 'ar'])->assertRedirect(route('dashboard'));
        $this->assertSame('ar', $user->fresh()->locale);

        $arabic = $this->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('lang="ar" dir="rtl"', $arabic);
        $this->assertStringContainsString('<h1>لوحة التحكم</h1>', $arabic);
        $this->assertStringContainsString('المواقع', $arabic);
        $this->assertStringContainsString('lang="en" title="اللغة">English</button>', $arabic);
        // Missing data is not converted into a false zero in any language.
        $this->assertStringContainsString('<bdi>—</bdi>', $arabic);
        $this->assertStringNotContainsString('$0.00', $arabic);

        $this->post(route('account.language'), ['locale' => 'en'])->assertRedirect();
        $this->assertNull($user->fresh()->locale);
        $this->get(route('dashboard'))->assertSee('dir="ltr"', false);
    }

    public function test_staff_consoles_stay_in_english_and_cannot_switch(): void
    {
        $this->seedIdentity();
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media'), RoleName::SuperAdmin);
        $admin->forceFill(['locale' => 'ar'])->save();
        $session = ['two_factor_passed_at' => now()->timestamp];

        $html = $this->actingAs($admin)->withSession($session)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('lang="en" dir="ltr"', $html);
        $this->assertStringNotContainsString('class="language-switch"', $html);
        $this->actingAs($admin)->withSession($session)->post(route('account.language'), ['locale' => 'ar'])->assertForbidden();
    }

    public function test_only_supported_languages_are_accepted(): void
    {
        $this->seedIdentity();
        $user = $this->makeUser($this->makeOrganization(OrganizationType::Publisher), RoleName::PublisherAdmin);
        $this->makePublisherFor($user);

        $this->actingAs($user)->post(route('account.language'), ['locale' => 'fr'])->assertSessionHasErrors('locale');
        $this->assertNull($user->fresh()->locale);
    }

    public function test_every_literal_on_publisher_pages_has_an_arabic_translation(): void
    {
        $arabic = json_decode(File::get(lang_path('ar.json')), true, flags: JSON_THROW_ON_ERROR);
        $missing = [];
        $scope = '#^(publisher/|dashboards/publisher|components/|support/customer|account/|notifications/|layouts/admin)#';
        foreach (File::allFiles(resource_path('views')) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            if (! preg_match($scope, $path)) {
                continue;
            }
            preg_match_all("/__\\('((?:[^'\\\\]|\\\\.)*)'/", $file->getContents(), $matches);
            foreach ($matches[1] as $key) {
                $key = stripcslashes($key);
                if (! array_key_exists($key, $arabic)) {
                    $missing[] = $path.': '.$key;
                }
            }
        }

        $this->assertSame([], array_values(array_unique($missing)));
        foreach ($arabic as $english => $translation) {
            $this->assertNotSame('', trim((string) $translation), 'Empty translation for: '.$english);
        }
    }
}
