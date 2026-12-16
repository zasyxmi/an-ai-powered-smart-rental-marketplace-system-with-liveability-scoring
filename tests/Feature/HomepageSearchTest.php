<?php

namespace Tests\Feature;

use App\Http\Requests\BrowsePropertiesRequest;
use App\Models\Property;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class HomepageSearchTest extends TestCase
{
    public function test_guest_can_search_from_the_homepage_without_database_or_external_requests(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $response = $this->get(route('home'))->assertOk()->assertSee('Find a place to rent')->assertSee('Create an account');
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[@role="search"]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertSame('GET', $form->getAttribute('method'));
        $this->assertSame(route('properties.index'), $form->getAttribute('action'));
        foreach (['q', 'property_type', 'max_rent', 'occupants', 'preference_mode'] as $field) {
            $this->assertCount(1, $xpath->query('.//*[@name="'.$field.'"]', $form));
        }
        foreach (Property::TYPES as $type) {
            $this->assertCount(1, $xpath->query('.//select[@name="property_type"]/option[@value="'.$type.'"]', $form));
        }
        $this->assertSame([], $queries);
        Http::assertNothingSent();
    }

    public function test_home_search_parameters_are_supported_by_existing_marketplace_validation(): void
    {
        $filters = ['q' => 'Cheras', 'property_type' => Property::TYPES[0], 'max_rent' => '1200.00', 'occupants' => '3', 'preference_mode' => 'strict'];
        $validator = Validator::make($filters, (new BrowsePropertiesRequest)->rules());
        $this->assertTrue($validator->passes(), $validator->errors()->toJson());
        $this->assertEquals($filters, $validator->validated());
    }
}
