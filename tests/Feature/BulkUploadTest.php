<?php

namespace Tests\Feature;

use App\Models\{Area, Attribute, AttributeValue, Category, Event, Offer, Organization, OrganizationVerification, StorePost, User};
use App\Services\{BulkUpload, BulkUploadSheet};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Hash, Schema};
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\{Permission, Role};
use Tests\TestCase;
use ZipArchive;

class BulkUploadTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('timestamp', fn ($date, $time) => "$date $time", 2);
        foreach ([new Area, new Attribute, new AttributeValue, new Category, new Event, new Offer, new Organization, new OrganizationVerification, new StorePost, new User, new \App\Models\StoreLocation] as $model) {
            Schema::create($model->getTable(), function (Blueprint $table) use ($model) {
                $table->id();
                foreach (array_unique($model->getFillable()) as $field) $table->text($field)->nullable();
                if ($model instanceof User) $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }
        (require database_path('migrations/2025_11_27_055404_create_permission_tables.php'))->up();
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->admin = User::create(['role' => 'admin', 'username' => 'admin']);
        $this->admin->assignRole(Role::findOrCreate('admin', 'sanctum'));
        Sanctum::actingAs($this->admin);
    }

    private function csv(array $rows): UploadedFile
    {
        $stream = fopen('php://temp', 'r+');
        foreach ($rows as $row) fputcsv($stream, $row, ',', '"', '');
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);
        return UploadedFile::fake()->createWithContent('upload.csv', $content);
    }

    private function upload(string $type, array $rows)
    {
        return $this->post('/api/admin/bulk-upload', ['type' => $type, 'file' => $this->csv($rows)], ['Accept' => 'application/json']);
    }

    public function test_store_upload_saves_optional_admin_create_fields(): void
    {
        $this->classification();
        $parent = User::create(['role' => 'organization', 'organization_name' => 'Parent Store']);
        $media = [['url' => 'https://example.com/interior.jpg', 'type' => 'image']];
        $hours = [['day' => 'Monday', 'open' => '09:00', 'close' => '22:00', 'closed' => false]];
        $sections = [['title' => 'Drinks', 'type' => 'Menu', 'order_no' => 1]];
        $items = [['type' => 'Menu', 'section_name' => 'Drinks', 'name' => 'Tea', 'price' => 50, 'order_no' => 1]];
        $row = [
            'organization_name' => 'Full Store', 'phone' => '01700000001',
            'categories' => 'Food', 'subcategories' => 'Cafe', 'filters' => 'Cuisine', 'filter_values' => 'Bangla',
            'email' => 'full@example.com', 'username' => 'fullstore', 'password' => 'custom-password',
            'address' => 'Example Road', 'area_name' => 'Dhanmondi', 'is_online' => 'yes',
            'business_type' => 'Cafe', 'public_subcategory' => 'Coffee shop', 'public_tag' => 'Popular',
            'parent_organization_name' => $parent->organization_name, 'is_verified' => 'yes',
            'about' => 'Store description', 'whatsapp' => '01700000002',
            'website_url' => 'https://example.com', 'facebook_url' => 'https://facebook.com/example',
            'instagram_url' => 'https://instagram.com/example', 'google_map_url' => 'https://maps.google.com/example',
            'avatar' => '/storage/logo.jpg', 'profile_banner' => '/storage/banner.jpg',
            'store_tags' => 'Coffee;Tea', 'payment_methods' => 'Cash;Card', 'facilities' => 'WiFi;Parking', 'highlights' => 'Fresh;Local',
            'opening_hours' => '9 AM to 10 PM', 'business_hours' => json_encode($hours),
            'interior_media' => json_encode($media), 'catalog_sections' => json_encode($sections), 'catalog_items' => json_encode($items),
        ];
        $response = $this->upload('organization', [array_keys($row), array_values($row)])->assertOk();
        $this->assertSame(1, $response->json('summary.created'), $response->getContent());
        $store = User::where('organization_name', 'Full Store')->firstOrFail();
        foreach (['email', 'username', 'address', 'business_type', 'public_subcategory', 'public_tag', 'about', 'whatsapp', 'website_url', 'facebook_url', 'instagram_url', 'google_map_url', 'avatar', 'profile_banner', 'opening_hours'] as $field) {
            $this->assertSame($row[$field], $store->$field, $field);
        }
        $this->assertTrue(Hash::check($row['password'], $store->password));
        $this->assertEquals($parent->id, $store->parent_org_id);
        $this->assertTrue($store->isOnline);
        foreach (['store_tags' => ['Coffee', 'Tea'], 'payment_methods' => ['Cash', 'Card'], 'facilities' => ['WiFi', 'Parking'], 'highlights' => ['Fresh', 'Local'], 'interior_media' => $media, 'business_hours' => $hours, 'catalog_sections' => $sections, 'catalog_items' => $items] as $field => $expected) {
            $this->assertSame($expected, $store->$field, $field);
        }
    }

    public function test_store_upload_rejects_invalid_optional_fields_without_creating_partial_stores(): void
    {
        $this->classification();
        foreach (['interior_media' => '[bad', 'business_hours' => '{}', 'catalog_sections' => 'null', 'catalog_items' => '1', 'is_verified' => 'maybe', 'parent_organization_name' => 'Missing parent', 'password' => 'short'] as $field => $value) {
            $this->upload('organization', [
                ['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values', $field],
                ['Invalid '.$field, '01700000001', 'Food', 'Cafe', 'Cuisine', 'Bangla', $value],
            ])->assertOk()->assertJsonPath('summary.failed', 1);
            $this->assertDatabaseMissing('users', ['organization_name' => 'Invalid '.$field]);
        }
    }

    public function test_store_upload_can_leave_a_store_unverified(): void
    {
        $this->classification();
        $this->upload('organization', [
            ['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values', 'is_verified'],
            ['Pending Store', '01700000001', 'Food', 'Cafe', 'Cuisine', 'Bangla', 'no'],
        ])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('results.0.message', 'Created and awaiting approval.');
        $this->assertFalse(User::where('organization_name', 'Pending Store')->firstOrFail()->is_verified);
    }

    public function test_category_types_accept_commas_and_reject_other_separators(): void
    {
        $parent = Category::create(['name' => 'Parent', 'status' => 'active', 'category_types' => ['store', 'offer', 'event']]);
        foreach (['category'] as $type) {
            $rows = [['name', 'category_types', ...($type === 'subcategory' ? ['parent_category'] : [])]];
            foreach ([' STORE, offer , EVENT ', 'store;offer', 'store|offer', 'store/offer', 'store offer'] as $i => $types) {
                $rows[] = [$type.' '.$i, $types, ...($type === 'subcategory' ? [$parent->name] : [])];
            }
            $response = $this->upload($type, $rows)->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.failed', 4);
            $this->assertSame(['store', 'offer', 'event'], Category::where('name', $type.' 0')->firstOrFail()->category_types);
            for ($i = 1; $i <= 4; $i++) {
                $this->assertStringContainsString('commas only', $response->json("results.$i.message"));
                $this->assertDatabaseMissing('categories', ['name' => $type.' '.$i]);
            }
        }
    }

    private function classification(): array
    {
        $area = Area::create(['name' => 'Dhanmondi']);
        $category = Category::create(['name' => 'Food', 'status' => 'active', 'category_types' => ['store', 'offer', 'event']]);
        $child = Category::create(['name' => 'Cafe', 'parent_id' => $category->id, 'status' => 'active', 'category_types' => ['store', 'offer', 'event']]);
        $filter = Attribute::create(['name' => 'Cuisine', 'status' => 'published', 'type' => 'store', 'types' => ['store', 'offer', 'event'], 'category_ids' => [$category->id], 'subcategory_ids' => [$child->id]]);
        $value = AttributeValue::create(['attribute_id' => $filter->id, 'value' => 'Bangla']);
        AttributeValue::create(['attribute_id' => $filter->id, 'value' => 'Chinese']);
        return [$area, $category, $child, $filter, $value];
    }

    public function test_separate_comma_filter_columns_match_by_position_and_support_multiple_values_per_filter(): void
    {
        [, $category, $child, $cuisine, $bangla] = $this->classification();
        $facilities = Attribute::create(['name' => 'Facilities', 'status' => 'published', 'types' => ['store', 'offer', 'event'], 'category_ids' => [$category->id], 'subcategory_ids' => [$child->id]]);
        $wifi = AttributeValue::create(['attribute_id' => $facilities->id, 'value' => 'WiFi']);
        $this->upload('organization', [
            ['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'],
            ['Paired Store', '01700000000', 'Food', 'Cafe', ' cuisine, Facilities, CUISINE ', ' Bangla, WiFi, Chinese '],
        ])->assertOk()->assertJsonPath('summary.created', 1);
        $store = User::where('organization_name', 'Paired Store')->firstOrFail();
        $expected = [
            ['attribute_id' => $cuisine->id, 'value_ids' => $cuisine->values->pluck('id')->all()],
            ['attribute_id' => $facilities->id, 'value_ids' => [$wifi->id]],
        ];
        $this->assertSame($expected, $store->store_filters);
        foreach (['offer', 'event'] as $type) {
            $this->upload($type, [
                ['name', 'organization_name', 'start_date', 'end_date', 'categories', 'subcategories', 'filters', 'filter_values'],
                ['Paired '.$type, 'Paired Store', now()->toDateString(), now()->toDateString(), 'Food', 'Cafe', 'Cuisine,Facilities,Cuisine', 'Bangla,WiFi,Chinese'],
            ])->assertOk()->assertJsonPath('summary.created', 1);
            $model = $type === 'offer' ? Offer::class : Event::class;
            $this->assertSame($expected, $model::firstOrFail()->attributes);
        }
    }

    public function test_filter_pair_errors_reject_the_entire_row_without_guessing_value_ownership(): void
    {
        $this->classification();
        $response = $this->upload('organization', [
            ['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'],
            ['Count mismatch', '01700000001', 'Food', 'Cafe', 'Cuisine', 'Bangla,Chinese'],
            ['Wrong value', '01700000002', 'Food', 'Cafe', 'Cuisine', 'WiFi'],
            ['Old equals', '01700000003', 'Food', 'Cafe', 'Cuisine=Bangla', 'Bangla'],
            ['Old pipe', '01700000004', 'Food', 'Cafe', 'Cuisine', 'Bangla|Chinese'],
            ['Old semicolon', '01700000005', 'Food', 'Cafe', 'Cuisine;Cuisine', 'Bangla,Chinese'],
            ['Empty entry', '01700000006', 'Food', 'Cafe', 'Cuisine,Cuisine', 'Bangla,'],
        ])->assertOk()->assertJsonPath('summary.failed', 6)->assertJsonPath('summary.created', 0);
        $this->assertStringContainsString('number of filter_values', $response->json('results.0.message'));
        $this->assertStringContainsString('Filter "Cuisine": Filter value "WiFi"', $response->json('results.1.message'));
        foreach (['organizations', 'organization_verifications', 'store_posts'] as $table) $this->assertDatabaseCount($table, 0);
        $this->assertSame(0, User::where('role', 'organization')->count());
    }

    public function test_categories_and_subcategories_accept_every_single_and_multiple_type_combination(): void
    {
        $combinations = ['store', 'offer', 'event', 'store,offer', 'store,event', 'offer,event', 'store,offer,event'];
        $rows = [['name', 'category_types']];
        foreach ($combinations as $i => $types) $rows[] = ['Category '.$i, $types];
        $this->upload('category', $rows)->assertOk()->assertJsonPath('summary.created', 7)->assertJsonPath('summary.failed', 0);
        foreach ($combinations as $i => $types) $this->assertSame(explode(',', $types), Category::where('name', 'Category '.$i)->firstOrFail()->category_types);

        $rows = [['name', 'parent_category']];
        foreach ($combinations as $i => $types) $rows[] = ['Subcategory '.$i, 'Category '.$i];
        $this->upload('subcategory', $rows)->assertOk()->assertJsonPath('summary.created', 7)->assertJsonPath('summary.failed', 0);
        foreach ($combinations as $i => $types) {
            $subcategory = Category::where('name', 'Subcategory '.$i)->firstOrFail();
            $this->assertSame(explode(',', $types), $subcategory->category_types);
            $this->assertEquals(Category::where('name', 'Category '.$i)->firstOrFail()->id, $subcategory->parent_id);
        }
        $this->upload('subcategory', [['name', 'parent_category'], ['Inherited', 'Category 6']])->assertOk()->assertJsonPath('summary.created', 1);
        $this->assertSame(['store', 'offer', 'event'], Category::where('name', 'Inherited')->firstOrFail()->category_types);
        $this->upload('subcategory', [['name', 'parent_category', 'category_types'], ['Old Format', 'Category 6', 'store']])->assertUnprocessable();
        $this->assertDatabaseMissing('categories', ['name' => 'Old Format']);
    }

    public function test_store_names_resolve_to_ids_and_approval_and_selected_filter_values_are_preserved(): void
    {
        [$area, $category, $child, $filter, $value] = $this->classification();
        $this->upload('organization', [
            ['organization_name', 'phone', 'area_name', 'categories', 'subcategories', 'filters', 'filter_values', 'is_online'],
            ['Example Cafe', '01700000000', '  DHANMONDI ', ' food ', 'Food > CAFE', 'cuisine', 'bangla', 'yes'],
        ])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.failed', 0);
        $store = User::where('organization_name', 'Example Cafe')->firstOrFail();
        $this->assertEquals($area->id, $store->area_id);
        $this->assertSame([$category->id], $store->categories);
        $this->assertSame([$child->id], $store->subcategory_ids);
        $this->assertSame([['attribute_id' => $filter->id, 'value_ids' => [$value->id]]], $store->store_filters);
        $this->assertTrue($store->isOnline);
        $this->assertTrue($store->is_verified);
        $this->assertTrue($store->ismanagedbyoworld);
        $this->assertSame('active', $store->status);
        $this->assertSame('01700000000', $store->phone);
        $this->assertTrue(Hash::check('01700000000', $store->password));
        $organization = Organization::where('user_id', $store->id)->firstOrFail();
        $this->assertSame('active', $organization->status);
        $this->assertSame('approved', $organization->verification_status);
        $this->assertTrue($organization->is_verified);
        $this->assertSame('approved', $organization->verification->status);
        $this->assertEquals($this->admin->id, $organization->verification->reviewed_by);
        $this->assertNotNull($organization->verification->reviewed_at);
    }

    public function test_bad_references_fail_independently_and_duplicates_do_not_approve_existing_stores(): void
    {
        $this->classification();
        $existing = User::create(['role' => 'organization', 'organization_name' => 'Existing', 'is_verified' => false]);
        $this->upload('organization', [
            ['organization_name', 'phone', 'area_name', 'categories', 'subcategories', 'filters', 'filter_values'],
            ['Missing Area', '01700000001', 'No such area', 'Food', 'Cafe', 'Cuisine', 'Bangla'],
            ['Good Store', '01700000002', '', 'Food', 'Cafe', 'Cuisine', 'Bangla'],
            ['existing', '01700000003', '', 'Food', 'Cafe', 'Cuisine', 'Bangla'],
            ['Good Store', '01700000002', '', 'Food', 'Cafe', 'Cuisine', 'Bangla'],
        ])->assertOk()->assertJsonPath('summary', ['total' => 4, 'created' => 1, 'skipped' => 2, 'failed' => 1])->assertJsonPath('results.0.row', 2);
        $this->assertFalse($existing->fresh()->is_verified);
        $this->assertDatabaseMissing('users', ['organization_name' => 'Missing Area']);
    }

    public function test_case_normalized_area_and_category_duplicates_and_subcategory_parent_mapping(): void
    {
        $this->upload('area', [['name'], ['Dhanmondi'], [' dhanMONDI ']])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.skipped', 1);
        $this->upload('category', [['name', 'category_types'], ['Food', 'store,offer,event'], [' food ', 'store']])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.skipped', 1);
        $this->upload('subcategory', [['parent_category', 'name'], [' FOOD ', 'Cafe'], ['Missing', 'Other']])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.failed', 1);
        $parent = Category::where('name', 'Food')->firstOrFail();
        $child = Category::where('name', 'Cafe')->firstOrFail();
        $this->assertEquals($parent->id, $child->parent_id);
        $this->assertSame($parent->category_types, $child->category_types);
    }

    public function test_ambiguous_subcategories_and_filter_values_are_reported_without_creating_stores(): void
    {
        [, $category, $child, $filter] = $this->classification();
        $other = Category::create(['name' => 'Shopping', 'status' => 'active', 'category_types' => ['store']]);
        Category::create(['name' => 'Cafe', 'status' => 'active', 'parent_id' => $other->id]);
        $this->upload('organization', [
            ['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'],
            ['Ambiguous', '01700000000', 'Food;Shopping', 'Cafe', 'Cuisine', 'Bangla'],
            ['Bad Filter', '01700000001', 'Food', 'Cafe', 'Cuisine', 'Missing'],
            ['Qualified', '01700000002', 'Food;Shopping', 'Food > Cafe', 'Cuisine', 'Bangla'],
        ])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.failed', 2);
        $this->assertDatabaseMissing('users', ['organization_name' => 'Ambiguous']);
        $this->assertDatabaseMissing('users', ['organization_name' => 'Bad Filter']);
    }

    public function test_duplicate_phone_is_rejected_after_normalization(): void
    {
        User::create(['role' => 'user', 'phone' => '+8801700000000']);
        $this->upload('organization', [['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'], ['Duplicate Phone', '01700000000', 'Food', 'Cafe', 'Cuisine', 'Bangla']])->assertOk()->assertJsonPath('summary.failed', 1);
        $this->assertDatabaseMissing('users', ['organization_name' => 'Duplicate Phone']);
    }

    public function test_offers_and_events_use_existing_creation_flow_and_linked_posts_and_skip_repeated_uploads(): void
    {
        [$area, $category, $child, $filter, $value] = $this->classification();
        $this->upload('organization', [['organization_name', 'phone', 'area_name', 'categories', 'subcategories', 'filters', 'filter_values'], ['Example Cafe', '01700000000', 'Dhanmondi', 'Food', 'Cafe', 'Cuisine', 'Bangla']])->assertOk()->assertJsonPath('summary.created', 1);
        $contacts = [
            'address' => '12 Cafe Road',
            'facebook_url' => 'https://facebook.com/examplecafe',
            'instagram_url' => 'https://instagram.com/examplecafe',
            'website_url' => 'https://example.com',
            'google_map_url' => 'https://maps.google.com/?q=Example+Cafe',
        ];
        User::where('organization_name', 'Example Cafe')->firstOrFail()->update($contacts);
        $start = now()->addDay()->format('Y-m-d');
        $end = now()->addDays(5)->format('Y-m-d');
        foreach (['offer', 'event'] as $type) {
            $rows = [['organization_name', 'name', 'start_date', 'end_date', 'categories', 'subcategories', 'filters', 'filter_values'], ['example cafe', 'Test '.$type, $start, $end, 'Food', 'Cafe', 'Cuisine', 'Bangla']];
            $this->upload($type, $rows)->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.failed', 0);
            $this->upload($type, $rows)->assertOk()->assertJsonPath('summary.skipped', 1);
            $model = $type === 'offer' ? Offer::class : Event::class;
            $item = $model::firstOrFail();
            $this->assertSame('draft', $item->status);
            if ($type === 'offer') {
                foreach ($contacts as $field => $expected) $this->assertSame($expected, $item->$field);
                $this->assertSame('01700000000', $item->phone_number);
            }
            $this->assertSame([$category->id], $item->category_ids);
            $this->assertSame([$child->id], $item->subcategory_ids);
            $this->assertEquals($area->id, $item->area_id);
            $this->assertSame([['attribute_id' => $filter->id, 'value_ids' => [$value->id]]], $item->attributes);
            $this->assertDatabaseHas('store_posts', ['type' => $type, 'source_id' => $item->id, 'organization_id' => $item->organization_id]);
        }
    }

    public function test_failed_approval_rolls_back_the_entire_row(): void
    {
        $this->classification();
        $this->mock(\App\Http\Controllers\Api\AdminStoreOnboardingController::class, function ($mock) {
            $mock->shouldReceive('approve')->once()->andThrow(new \RuntimeException('Simulated approval failure'));
        });
        $this->upload('organization', [['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'], ['Rollback Store', '01700000000', 'Food', 'Cafe', 'Cuisine', 'Bangla']])->assertOk()->assertJsonPath('summary.failed', 1);
        $this->assertDatabaseMissing('users', ['organization_name' => 'Rollback Store']);
        $this->assertDatabaseCount('organizations', 0);
        $this->assertDatabaseCount('organization_verifications', 0);
    }

    public function test_file_headers_row_limits_and_extensions_are_validated_before_writes(): void
    {
        $this->upload('organization', [['organization_name', 'phone', 'area_id'], ['Wrong Header', '01700000000', '1']])->assertUnprocessable();
        $this->upload('area', [['name', 'name'], ['One', 'Two']])->assertUnprocessable();
        $this->upload('area', [['order'], ['1']])->assertUnprocessable();
        $this->upload('area', [['name']])->assertUnprocessable();
        $rows = [['name']];
        for ($i = 0; $i < 501; $i++) $rows[] = ['Area '.$i];
        $this->upload('area', $rows)->assertUnprocessable();
        $this->assertDatabaseCount('areas', 0);
        $this->post('/api/admin/bulk-upload', ['type' => 'area', 'file' => UploadedFile::fake()->createWithContent('bad.xls', 'bad')], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    private function xlsx(string $worksheet, ?string $strings = null): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bulk');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Upload" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
        if ($strings) $zip->addFromString('xl/sharedStrings.xml', $strings);
        $zip->close();
        $file = UploadedFile::fake()->createWithContent('upload.xlsx', file_get_contents($path));
        unlink($path);
        return $file;
    }

    public function test_xlsx_shared_strings_inline_strings_and_sparse_rows_are_read(): void
    {
        $file = $this->xlsx('<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="inlineStr"><is><t>order</t></is></c></row><row r="4"><c r="A4" t="s"><v>1</v></c><c r="B4"><v>2</v></c></row></sheetData></worksheet>', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>name</t></si><si><r><t>ধান</t></r><r><t>মন্ডি</t></r></si></sst>');
        $this->post('/api/admin/bulk-upload', ['type' => 'area', 'file' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('results.0.row', 4);
        $this->assertDatabaseHas('areas', ['name' => 'ধানমন্ডি', 'order' => 2]);
    }

    public function test_xlsx_formulas_and_invalid_workbooks_are_rejected(): void
    {
        $file = $this->xlsx('<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>name</t></is></c></row><row r="2"><c r="A2"><f>1+1</f><v>2</v></c></row></sheetData></worksheet>');
        $this->post('/api/admin/bulk-upload', ['type' => 'area', 'file' => $file], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/api/admin/bulk-upload', ['type' => 'area', 'file' => UploadedFile::fake()->createWithContent('bad.xlsx', 'not a zip')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('areas', 0);
    }

    public function test_all_download_templates_have_headers_matching_the_import_schema(): void
    {
        foreach (BulkUpload::schemas() as $type => $schema) {
            $this->get('/api/admin/bulk-upload/template?type='.$type)->assertOk()->assertDownload($type.'-upload-template.xlsx');
            $file = new UploadedFile(resource_path('bulk-upload/'.$type.'.xlsx'), 'template.xlsx', null, null, true);
            try {
                app(BulkUploadSheet::class)->read($file, $schema['columns']);
                $this->fail('The blank template must require a data row.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertStringContainsString('Add at least one data row', $e->getMessage());
            }
        }
    }

    public function test_staff_permissions_cannot_be_bypassed_by_changing_upload_type(): void
    {
        $staff = Role::findOrCreate('Area Staff', 'sanctum');
        foreach (['bulk-upload', 'areas'] as $section) $staff->givePermissionTo(Permission::findOrCreate("staff.$section.manage", 'sanctum'));
        $this->admin->assignRole($staff);
        $this->admin->unsetRelation('roles');
        $this->getJson('/api/admin/bulk-upload')->assertOk()->assertJsonCount(1, 'types')->assertJsonPath('types.0.type', 'area');
        $this->upload('area', [['name'], ['Permitted']])->assertOk()->assertJsonPath('summary.created', 1);
        $this->upload('organization', [['organization_name', 'phone'], ['Forbidden', '01700000000']])->assertForbidden();
        $this->get('/api/admin/bulk-upload/template?type=organization', ['Accept' => 'application/json'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['organization_name' => 'Forbidden']);
        $staff->givePermissionTo(Permission::findOrCreate('staff.organizations.manage', 'sanctum'));
        $this->admin->unsetRelation('roles');
        $this->upload('organization', [['organization_name', 'phone'], ['Still Forbidden', '01700000000']])->assertForbidden();
        $staff->givePermissionTo(Permission::findOrCreate('staff.store-onboardings.manage', 'sanctum'));
        $this->admin->unsetRelation('roles');
        $this->classification();
        $this->upload('organization', [['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'], ['Allowed', '01700000000', 'Food', 'Cafe', 'Cuisine', 'Bangla']])->assertOk()->assertJsonPath('summary.created', 1);
    }

    public function test_store_xlsx_upload_preserves_phone_text_and_approves_the_store(): void
    {
        $this->classification();
        $file = $this->xlsx('<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>organization_name</t></is></c><c r="B1" t="inlineStr"><is><t>phone</t></is></c><c r="C1" t="inlineStr"><is><t>categories</t></is></c><c r="D1" t="inlineStr"><is><t>subcategories</t></is></c><c r="E1" t="inlineStr"><is><t>filters</t></is></c><c r="F1" t="inlineStr"><is><t>filter_values</t></is></c></row><row r="2"><c r="A2" t="inlineStr"><is><t>Excel Store</t></is></c><c r="B2" t="s"><v>0</v></c><c r="C2" t="inlineStr"><is><t>Food</t></is></c><c r="D2" t="inlineStr"><is><t>Cafe</t></is></c><c r="E2" t="inlineStr"><is><t>Cuisine</t></is></c><c r="F2" t="inlineStr"><is><t>Bangla</t></is></c></row></sheetData></worksheet>', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>01700000000</t></si></sst>');
        $this->post('/api/admin/bulk-upload', ['type' => 'organization', 'file' => $file], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('users', ['organization_name' => 'Excel Store', 'phone' => '01700000000', 'is_verified' => true, 'status' => 'active']);
    }

    public function test_store_filters_can_include_offer_and_event_filters_as_in_the_quick_create_form(): void
    {
        [, , , $filter] = $this->classification();
        $filter->update(['types' => ['offer', 'event']]);
        $this->upload('organization', [['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'], ['Filter Store', '01700000000', 'Food', 'Cafe', 'Cuisine', 'Bangla']])->assertOk()->assertJsonPath('summary.created', 1);
        $this->assertCount(1, User::where('organization_name', 'Filter Store')->firstOrFail()->store_filters[0]['value_ids']);
    }

    public function test_bulk_view_permission_cannot_write_even_with_section_manage_permission(): void
    {
        $staff = Role::findOrCreate('Read Uploads', 'sanctum');
        foreach (['staff.bulk-upload.view', 'staff.areas.manage'] as $permission) $staff->givePermissionTo(Permission::findOrCreate($permission, 'sanctum'));
        $this->admin->assignRole($staff);
        $this->admin->unsetRelation('roles');
        $this->getJson('/api/admin/bulk-upload')->assertOk();
        $this->upload('area', [['name'], ['Forbidden']])->assertForbidden();
        $this->assertDatabaseCount('areas', 0);
    }

    public function test_ordinary_users_cannot_upload(): void
    {
        $user = User::create(['role' => 'user']);
        Sanctum::actingAs($user);
        $this->upload('area', [['name'], ['Forbidden']])->assertForbidden();
        $this->assertDatabaseCount('areas', 0);
    }

    public function test_upload_types_require_the_crucial_fields_in_each_row(): void
    {
        $cases = [
            'category' => ['name' => 'Missing Type', 'category_types' => ''],
            'subcategory' => ['name' => 'Missing Parent', 'parent_category' => ''],
            'filter' => ['name' => 'Missing Type', 'filter_types' => '', 'values' => 'One'],
            'organization' => ['organization_name' => 'Incomplete Store', 'phone' => '01700000000', 'categories' => '', 'subcategories' => '', 'filters' => '', 'filter_values' => ''],
            'offer' => ['name' => 'Incomplete Offer', 'organization_name' => '', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'categories' => '', 'subcategories' => '', 'filters' => '', 'filter_values' => ''],
            'event' => ['name' => 'Incomplete Event', 'organization_name' => '', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'categories' => '', 'subcategories' => '', 'filters' => '', 'filter_values' => ''],
        ];
        foreach ($cases as $type => $row) {
            $response = $this->upload($type, [array_keys($row), array_values($row)])->assertOk()->assertJsonPath('summary.failed', 1)->assertJsonPath('summary.created', 0)->assertJsonPath('results.0.row', 2);
            foreach ($row as $field => $value) if ($value === '') $this->assertArrayHasKey($field, $response->json('results.0.errors'));
        }
        foreach (['categories', 'attributes', 'organizations', 'offers', 'events', 'store_posts'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_unmatched_store_references_report_specific_errors_and_leave_the_whole_row_unsaved(): void
    {
        $this->classification();
        $header = ['organization_name', 'phone', 'area_name', 'categories', 'subcategories', 'filters', 'filter_values'];
        $this->upload('organization', [
            $header,
            ['Bad Area', '01700000001', 'Missing Area', 'Food', 'Cafe', 'Cuisine', 'Bangla'],
            ['Bad Category', '01700000002', 'Dhanmondi', 'Missing Category', 'Cafe', 'Cuisine', 'Bangla'],
            ['Bad Subcategory', '01700000003', 'Dhanmondi', 'Food', 'Missing Subcategory', 'Cuisine', 'Bangla'],
            ['Bad Filter', '01700000004', 'Dhanmondi', 'Food', 'Cafe', 'Missing Filter', 'Bangla'],
            ['Bad Value', '01700000005', 'Dhanmondi', 'Food', 'Cafe', 'Cuisine', 'Missing Value'],
            ['Good', '01700000006', 'Dhanmondi', 'Food', 'Cafe', 'Cuisine', 'Bangla'],
        ])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.failed', 5)
            ->assertJsonPath('results.0.errors.area_name.0', 'Area name "Missing Area" does not match any existing area.')
            ->assertJsonPath('results.1.errors.categories.0', 'Category name "Missing Category" does not match an active category for this upload type.')
            ->assertJsonPath('results.2.errors.subcategories.0', 'Subcategory name "Missing Subcategory" does not match an active subcategory under the selected category names.')
            ->assertJsonPath('results.3.errors.filters.0', 'Filter name "Missing Filter" does not match a published, unexpired filter for the selected categories, subcategories and upload type.')
            ->assertJsonPath('results.4.errors.filter_values.0', 'Filter "Cuisine": Filter value "Missing Value" does not match a value of the selected filter.');
        $this->assertSame(['Good'], User::where('role', 'organization')->pluck('organization_name')->all());
        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('organization_verifications', 1);
    }

    public function test_unmatched_store_names_block_both_offers_and_events_without_creating_posts(): void
    {
        foreach (['offer', 'event'] as $type) {
            $this->upload($type, [
                ['name', 'organization_name', 'start_date', 'end_date', 'categories', 'subcategories', 'filters', 'filter_values'],
                ['Unmatched', 'Missing Store', now()->toDateString(), now()->addDay()->toDateString(), 'Food', 'Cafe', 'Cuisine', 'Bangla'],
            ])->assertOk()->assertJsonPath('summary.failed', 1)->assertJsonPath('results.0.errors.organization_name.0', 'Store name "Missing Store" does not match any existing store. Upload the store first.');
        }
        foreach (['offers', 'events', 'store_posts'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_filter_upload_validates_type_category_subcategory_and_values(): void
    {
        $category = Category::create(['name' => 'Food', 'status' => 'active', 'category_types' => ['store', 'offer', 'event']]);
        $subcategory = Category::create(['name' => 'Cafe', 'parent_id' => $category->id, 'status' => 'active']);
        $this->upload('filter', [
            ['name', 'filter_types', 'values', 'categories', 'subcategories'],
            ['Wrong Type', 'invalid', 'One,Two', '', ''],
            ['Wrong Category', 'store', 'One,Two', 'Missing', ''],
            ['Wrong Subcategory', 'store', 'One,Two', 'Food', 'Missing'],
            ['Cuisine', 'store,offer,event', 'Bangla,Chinese', 'Food', 'Cafe'],
            ['cuisine', 'store,offer,event', 'Bangla,Chinese', 'Food', 'Cafe'],
            ['Global', 'store', 'One,Two', '', ''],
        ])->assertOk()->assertJsonPath('summary', ['total' => 6, 'created' => 2, 'skipped' => 1, 'failed' => 3]);
        $filter = Attribute::where('name', 'Cuisine')->firstOrFail();
        $this->assertSame(['store', 'offer', 'event'], $filter->types);
        $this->assertSame([$category->id], $filter->category_ids);
        $this->assertSame([$subcategory->id], $filter->subcategory_ids);
        $this->assertSame(['Bangla', 'Chinese'], $filter->values->pluck('value')->all());
        $this->assertSame('published', $filter->status);
        $this->assertDatabaseCount('attribute_values', 4);
    }

    public function test_filter_upload_requires_attribute_manage_permission(): void
    {
        $staff = Role::findOrCreate('Filter Staff', 'sanctum');
        $staff->givePermissionTo(Permission::findOrCreate('staff.bulk-upload.manage', 'sanctum'));
        $this->admin->assignRole($staff);
        $this->admin->unsetRelation('roles');
        $this->upload('filter', [['name', 'filter_types', 'values'], ['Denied', 'store', 'One']])->assertForbidden();
        $staff->givePermissionTo(Permission::findOrCreate('staff.attributes.manage', 'sanctum'));
        $this->admin->unsetRelation('roles');
        $this->upload('filter', [['name', 'filter_types', 'values'], ['Allowed', 'store', 'One']])->assertOk()->assertJsonPath('summary.created', 1);
    }

    public function test_filter_types_and_values_use_commas_and_reject_semicolons(): void
    {
        $this->upload('filter', [
            ['name', 'filter_types', 'values'],
            ['Valid', ' STORE, offer, EVENT ', ' One, Two '],
            ['Bad Types', 'store;offer', 'One,Two'],
            ['Bad Values', 'store', 'One;Two'],
            ['Empty Value', 'store', 'One,,Two'],
        ])->assertOk()->assertJsonPath('summary.created', 1)->assertJsonPath('summary.failed', 3);
        $filter = Attribute::where('name', 'Valid')->firstOrFail();
        $this->assertSame(['store', 'offer', 'event'], $filter->types);
        $this->assertSame(['One', 'Two'], $filter->values->pluck('value')->all());
        $this->assertDatabaseCount('attributes', 1);
        $this->assertDatabaseCount('attribute_values', 2);
    }

    public function test_offers_and_events_reject_each_unmatched_classification_without_partial_posts(): void
    {
        $this->classification();
        $this->upload('organization', [['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'], ['Known Store', '01700000000', 'Food', 'Cafe', 'Cuisine', 'Bangla']])->assertOk()->assertJsonPath('summary.created', 1);
        foreach (['offer', 'event'] as $type) {
            $date = now()->toDateString();
            $response = $this->upload($type, [
                ['name', 'organization_name', 'start_date', 'end_date', 'categories', 'subcategories', 'filters', 'filter_values'],
                ['Wrong Category', 'Known Store', $date, $date, 'Missing', 'Cafe', 'Cuisine', 'Bangla'],
                ['Wrong Subcategory', 'Known Store', $date, $date, 'Food', 'Missing', 'Cuisine', 'Bangla'],
                ['Wrong Filter', 'Known Store', $date, $date, 'Food', 'Cafe', 'Missing', 'Bangla'],
                ['Wrong Value', 'Known Store', $date, $date, 'Food', 'Cafe', 'Cuisine', 'Missing'],
            ])->assertOk()->assertJsonPath('summary.failed', 4)->assertJsonPath('summary.created', 0);
            foreach (['categories', 'subcategories', 'filters', 'filter_values'] as $i => $field) $this->assertArrayHasKey($field, $response->json("results.$i.errors"));
        }
        foreach (['offers', 'events', 'store_posts'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_offer_errors_identify_categories_subcategories_and_filter_values_not_assigned_to_its_store(): void
    {
        [, , , $filter] = $this->classification();
        $this->upload('organization', [['organization_name', 'phone', 'categories', 'subcategories', 'filters', 'filter_values'], ['Known Store', '01700000000', 'Food', 'Cafe', 'Cuisine', 'Bangla']])->assertOk()->assertJsonPath('summary.created', 1);
        $this->upload('offer', [
            ['name', 'organization_name', 'start_date', 'end_date', 'categories', 'subcategories', 'filters', 'filter_values'],
            ['Unassigned value', 'Known Store', now()->toDateString(), now()->toDateString(), 'Food', 'Cafe', 'Cuisine', 'Chinese'],
        ])->assertOk()->assertJsonPath('summary.failed', 1)->assertJsonPath('results.0.errors.filter_values.0', 'Filter value "Chinese" for "Cuisine" is not assigned to store "Known Store".');
        $parent = Category::create(['name' => 'Shopping', 'status' => 'active', 'category_types' => ['offer']]);
        $child = Category::create(['name' => 'Fashion', 'parent_id' => $parent->id, 'status' => 'active']);
        $attribute = Attribute::create(['name' => 'Style', 'status' => 'published', 'types' => ['offer'], 'category_ids' => [$parent->id], 'subcategory_ids' => [$child->id]]);
        AttributeValue::create(['attribute_id' => $attribute->id, 'value' => 'Casual']);
        $this->upload('offer', [
            ['name', 'organization_name', 'start_date', 'end_date', 'categories', 'subcategories', 'filters', 'filter_values'],
            ['Unassigned categories', 'Known Store', now()->toDateString(), now()->toDateString(), 'Shopping', 'Fashion', 'Style', 'Casual'],
        ])->assertOk()->assertJsonPath('summary.failed', 1)
            ->assertJsonPath('results.0.errors.categories.0', 'Category "Shopping" is not assigned to store "Known Store".')
            ->assertJsonPath('results.0.errors.subcategories.0', 'Subcategory "Fashion" is not assigned to store "Known Store".')
            ->assertJsonPath('results.0.errors.filters.0', 'Filter "Style" is not assigned to store "Known Store".');
        $this->assertDatabaseCount('offers', 0);
        $this->assertDatabaseCount('store_posts', 0);
    }
}
