<?php

namespace App\Services;

use App\Http\Controllers\Api\{AdminController, AdminStoreOnboardingController, OrganizationController};
use App\Models\{Area, Attribute, Category, Event, Offer, User};
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class BulkUpload
{
    public static function schemas(): array
    {
        $column = fn ($name, $required, $description) => compact('name', 'required', 'description');
        $classification = [
            $column('categories', true, 'Required existing parent category names separated by semicolons.'),
            $column('subcategories', true, 'Required existing subcategory names separated by semicolons. Use Parent > Child when names repeat.'),
            $column('filters', true, 'Required filter names separated by commas, for example Cuisine,Facilities. Repeat a filter name to select multiple values.'),
            $column('filter_values', true, 'Required value names separated by commas, in the same order as filters. Example: Bangla,WiFi for Cuisine,Facilities.'),
        ];
        $category = [
            $column('name', true, 'Category or subcategory name, maximum 100 characters.'),
            $column('category_types', true, 'Required: one or more types separated by commas only. Examples: store or store,offer or store,offer,event.'),
            $column('status', false, 'active (default), inactive, or archived.'),
            $column('description', false, 'Description.'),
            $column('short_name', false, 'Short name, maximum 50 characters.'),
            $column('order', false, 'Display order, a whole number of 0 or greater.'),
        ];
        $dates = [
            $column('start_date', true, 'Date as text: YYYY-MM-DD. For events, no earlier than one year ago.'),
            $column('end_date', true, 'Date as text: YYYY-MM-DD, on or after start_date.'),
            $column('start_time', false, 'Time as text: HH:MM (24-hour).'),
            $column('end_time', false, 'Time as text: HH:MM (24-hour).'),
        ];
        $content = [
            $column('organization_name', true, 'Exact existing store name. Import the store first.'),
            $column('name', true, 'Offer or event name, maximum 200 characters.'),
            ...$dates,
            ...$classification,
            $column('status', false, 'draft (default), published, scheduled, expired, or canceled. Existing lifecycle rules still apply.'),
            $column('thumbnail', false, 'Image URL or existing uploaded image path, maximum 500 characters.'),
        ];
        return [
            'area' => ['label' => 'Area', 'section' => 'areas', 'columns' => [
                $column('name', true, 'Area name, maximum 150 characters.'),
                $column('order', false, 'Display order, a whole number of 0 or greater.'),
            ]],
            'category' => ['label' => 'Category', 'section' => 'categories', 'columns' => $category],
            'subcategory' => ['label' => 'Subcategory', 'section' => 'categories', 'columns' => [
                $column('parent_category', true, 'Existing active parent category name.'),
                ...array_values(array_filter($category, fn ($item) => $item['name'] !== 'category_types')),
            ]],
            'filter' => ['label' => 'Filter', 'section' => 'attributes', 'columns' => [
                $column('name', true, 'Filter name, maximum 255 characters.'),
                $column('filter_types', true, 'Required: one or more types separated by commas only, for example store,offer,event.'),
                $column('values', true, 'Required filter value names separated by commas, for example Bangla,Chinese.'),
                $column('categories', false, 'Existing parent category names separated by semicolons. Blank applies to all categories.'),
                $column('subcategories', false, 'Existing subcategory names separated by semicolons. Each must belong to a selected category.'),
                $column('start_date', false, 'Date as text: YYYY-MM-DD. Defaults to today.'),
                $column('end_date', false, 'Date as text: YYYY-MM-DD, on or after start_date. Required when auto_expires is yes.'),
                $column('auto_expires', false, 'yes/no, true/false, or 1/0. Default no.'),
                $column('status', false, 'published (default), draft, or expired.'),
            ]],
            'organization' => ['label' => 'Organization / Store', 'section' => 'organizations', 'columns' => [
                $column('organization_name', true, 'Distinct store or branch name, maximum 255 characters.'),
                $column('phone', true, 'Phone as text, 6 to 30 characters. Used as the initial password unless password is supplied.'),
                $column('email', false, 'Unique valid email. Blank generates a placeholder email.'),
                $column('address', false, 'Street address, maximum 255 characters.'),
                $column('area_name', false, 'Existing area name.'),
                $column('is_online', false, 'yes/no, true/false, or 1/0. Default no.'),
                ...$classification,
                $column('about', false, 'Store description.'),
                $column('whatsapp', false, 'WhatsApp number as text, maximum 30 characters.'),
                $column('website_url', false, 'Website URL, maximum 500 characters.'),
                $column('facebook_url', false, 'Facebook URL, maximum 500 characters.'),
                $column('instagram_url', false, 'Instagram URL, maximum 500 characters.'),
                $column('google_map_url', false, 'Google Maps URL, maximum 500 characters.'),
                $column('username', false, 'Unique username, maximum 50 characters. Blank generates one from the store name.'),
                $column('password', false, 'Initial password, at least 6 characters. Blank uses the phone number.'),
                $column('business_type', false, 'Business type, maximum 100 characters.'),
                $column('public_subcategory', false, 'Public subcategory label, maximum 100 characters.'),
                $column('public_tag', false, 'Public tag, maximum 50 characters.'),
                $column('is_verified', false, 'yes/no, true/false, or 1/0. Default yes with automatic approval. No leaves the store awaiting approval.'),
                $column('parent_organization_name', false, 'Existing parent store name for a branch. Import the parent first. The parent must not itself be a branch.'),
                $column('store_tags', false, 'Tags separated by semicolons. Maximum 30 tags, each up to 100 characters.'),
                $column('avatar', false, 'Logo image URL or existing uploaded path, maximum 500 characters.'),
                $column('profile_banner', false, 'Profile banner URL or existing uploaded path, maximum 500 characters.'),
                $column('interior_media', false, 'JSON array, for example [{"url":"https://example.com/interior.jpg","type":"image"}]. Maximum 20 items. Type is image or video.'),
                $column('opening_hours', false, 'Opening hours summary, maximum 120 characters.'),
                $column('business_hours', false, 'JSON array, for example [{"day":"Monday","open":"09:00","close":"22:00","closed":false,"always_open":false}].'),
                $column('payment_methods', false, 'Payment methods separated by semicolons, for example Cash;Card;bKash.'),
                $column('facilities', false, 'Facilities separated by semicolons, for example WiFi;Parking.'),
                $column('highlights', false, 'Highlights separated by semicolons.'),
                $column('catalog_sections', false, 'JSON array, for example [{"title":"Drinks","type":"Menu","order_no":1}]. Section type is Menu, Products or Services.'),
                $column('catalog_items', false, 'JSON array, for example [{"type":"Menu","section_name":"Drinks","name":"Tea","price":50,"order_no":1}]. Use the matching section title in section_name.'),
            ]],
            'offer' => ['label' => 'Offer', 'section' => 'offers', 'columns' => [
                ...$content,
                $column('details', false, 'Offer description.'),
                $column('discount_type', false, 'percentage, flat, bogo, or custom.'),
                $column('discount_value', false, 'Number of 0 or greater.'),
                $column('offer_type', false, 'regular (default) or exclusive.'),
                $column('images', false, 'Image URLs or uploaded paths separated by semicolons.'),
            ]],
            'event' => ['label' => 'Events', 'section' => 'events', 'columns' => [
                ...$content,
                $column('description', false, 'Event description.'),
                $column('area_name', false, 'Existing area name. Defaults to the store area when blank.'),
                $column('location', false, 'Venue name, maximum 255 characters.'),
                $column('address', false, 'Event street address, maximum 255 characters.'),
                $column('banner', false, 'Banner URLs or uploaded paths separated by semicolons.'),
            ]],
        ];
    }

    public function create(string $type, array $row, Request $actor): array
    {
        $schema = self::schemas()[$type];
        $rules = [];
        foreach ($schema['columns'] as $column) $rules[$column['name']] = [$column['required'] ? 'required' : 'nullable', 'string'];
        $labels = ['organization_name' => 'store name', 'parent_category' => 'parent category name', 'categories' => 'category names',
            'subcategories' => 'subcategory names', 'filters' => 'filter names', 'filter_values' => 'filter values', 'category_types' => 'category type', 'filter_types' => 'filter type'];
        Validator::make($row, $rules, ['required' => 'The :attribute is required for a '.strtolower($schema['label']).' upload.'], $labels)->validate();
        $row = array_filter($row, fn ($value) => $value !== '');

        return match ($type) {
            'area' => $this->area($row, $actor),
            'category', 'subcategory' => $this->category($type, $row, $actor),
            'filter' => $this->filter($row, $actor),
            'organization' => $this->organization($row, $actor),
            'offer', 'event' => $this->content($type, $row, $actor),
        };
    }

    public static function normalize(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value), 'UTF-8');
    }

    private function names(?string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(';', $value ?? '')), fn ($name) => $name !== '')));
    }

    private function resolve(Collection $items, string $name, string $field, string $label, string $property = 'name')
    {
        $matches = $items->filter(fn ($item) => self::normalize((string) $item->$property) === self::normalize($name));
        if ($matches->count() !== 1) {
            $missing = match ($field) {
                'area_name' => "Area name \"$name\" does not match any existing area.",
                'organization_name' => "Store name \"$name\" does not match any existing store. Upload the store first.",
                'parent_category' => "Parent category name \"$name\" does not match any active parent category.",
                'categories' => "Category name \"$name\" does not match an active category for this upload type.",
                'subcategories' => "Subcategory name \"$name\" does not match an active subcategory under the selected category names.",
                'filters' => "Filter name \"$name\" does not match a published, unexpired filter for the selected categories, subcategories and upload type.",
                'filter_values' => "Filter value \"$name\" does not match a value of the selected filter.",
                default => "$label \"$name\" does not match an existing record.",
            };
            $this->fail($field, $matches->isEmpty() ? $missing : "$label \"$name\" matches multiple records. Use a more specific name or correct the duplicate records.");
        }
        return $matches->first();
    }

    private function duplicate(Collection $items, string $name, string $property = 'name'): bool
    {
        return $items->contains(fn ($item) => self::normalize((string) $item->$property) === self::normalize($name));
    }

    private function skipped(string $message): array
    {
        return ['status' => 'skipped', 'message' => $message];
    }

    private function saved($response, string $key): array
    {
        $data = $response->getData(true);
        if ($response->getStatusCode() >= 400 || empty($data[$key]['id'])) $this->fail('row', $data['error'] ?? $data['message'] ?? 'The record could not be created.');
        return ['status' => 'created', 'id' => $data[$key]['id'], 'message' => 'Created successfully.'];
    }

    private function request(Request $actor, array $data): Request
    {
        $request = Request::create('/api/admin/bulk-upload', 'POST', $data);
        $request->setUserResolver(fn () => $actor->user());
        return $request;
    }

    private function area(array $row, Request $actor): array
    {
        if ($this->duplicate(Area::all(), $row['name'])) return $this->skipped('An area with this name already exists.');
        return $this->saved(app(AdminController::class)->storeArea($this->request($actor, $row)), 'area');
    }

    private function category(string $type, array $row, Request $actor): array
    {
        $parent = $type === 'subcategory'
            ? $this->resolve(Category::whereNull('parent_id')->where('status', 'active')->get(), $row['parent_category'], 'parent_category', 'Parent category') : null;
        $siblings = Category::where('parent_id', $parent?->id)->get();
        if ($this->duplicate($siblings, $row['name'])) return $this->skipped('A category with this name already exists under the same parent.');
        if ($parent) $row['parent_id'] = $parent->id;
        if ($parent) {
            $row['category_types'] = $this->categoryTypes($parent);
        } elseif (isset($row['category_types'])) {
            $row['category_types'] = array_map(fn ($value) => strtolower(trim($value)), explode(',', $row['category_types']));
        } else {
            $row['category_types'] = $parent ? $this->categoryTypes($parent) : ['store', 'offer'];
        }
        Validator::make($row, ['category_types' => ['required', 'array', 'min:1'], 'category_types.*' => ['in:store,offer,event']], [
            'category_types.*.in' => 'Use one or more of store, offer and event in category_types, separated by commas only. Example: store,offer,event.',
        ])->validate();
        if ($parent && array_diff($row['category_types'], $this->categoryTypes($parent))) $this->fail('category_types', 'Subcategory types must belong to the parent category types.');
        $row['status'] = strtolower($row['status'] ?? 'active');
        return $this->saved(app(AdminController::class)->storeCategory($this->request($actor, $row)), 'category');
    }

    private function categoryTypes(Category $category): array
    {
        return $category->category_types ?: ($category->is_event_category ? ['event'] : ['store', 'offer']);
    }

    private function filter(array $row, Request $actor): array
    {
        $types = array_map(fn ($value) => strtolower(trim($value)), explode(',', $row['filter_types']));
        Validator::make(['filter_types' => $types], [
            'filter_types' => ['required', 'array', 'min:1'],
            'filter_types.*' => ['in:store,offer,event'],
        ], ['filter_types.*.in' => 'Filter type must be store, offer or event. Separate multiple types with commas only. Example: store,offer,event.'])->validate();
        if (str_contains($row['values'], ';')) $this->fail('values', 'Separate filter value names with commas only. Example: Bangla,Chinese.');
        $values = array_map('trim', explode(',', $row['values']));
        Validator::make(['values' => $values], ['values' => ['required', 'array', 'min:1'], 'values.*' => ['required', 'string', 'max:255']])->validate();
        $keys = array_map(self::normalize(...), $values);
        if (count(array_unique($keys)) !== count($keys)) $this->fail('values', 'Filter value names must be unique within the filter.');
        [$categories, $subcategories] = $this->classifications($row, $types, false);
        $sameIds = function ($left, $right) {
            sort($left); sort($right);
            return $left === $right;
        };
        foreach (Attribute::all() as $existing) {
            if (self::normalize($existing->name) === self::normalize($row['name'])
                && $sameIds($existing->types ?: [$existing->type], $types)
                && $sameIds(array_map('intval', $existing->category_ids ?: array_filter([$existing->category_id])), $categories)
                && $sameIds(array_map('intval', $existing->subcategory_ids ?: array_filter([$existing->subcategory_id])), $subcategories)) {
                return $this->skipped('A filter with this name, type and category selection already exists.');
            }
        }
        foreach (['start_date', 'end_date'] as $field) if (isset($row[$field])) {
            Validator::make($row, [$field => ['date_format:Y-m-d']])->validate();
        }
        $expires = $this->boolean($row['auto_expires'] ?? 'no', 'auto_expires');
        if ($expires && !isset($row['end_date'])) $this->fail('end_date', 'End date is required when the filter expires automatically.');
        return $this->saved(app(AdminController::class)->storeAttribute($this->request($actor, [
            'name' => $row['name'], 'types' => $types, 'values' => $values,
            'category_ids' => $categories, 'subcategory_ids' => $subcategories,
            'start_date' => $row['start_date'] ?? now('Asia/Dhaka')->toDateString(), 'end_date' => $row['end_date'] ?? null,
            'auto_expires' => $expires, 'status' => strtolower($row['status'] ?? 'published'),
        ])), 'attribute');
    }

    private function classifications(array $row, string|array $type, bool $required = true): array
    {
        if ($required && !$this->names($row['categories'] ?? null)) $this->fail('categories', 'At least one category name is required.');
        if ($required && !$this->names($row['subcategories'] ?? null)) $this->fail('subcategories', 'At least one subcategory name is required.');
        $parents = Category::whereNull('parent_id')->where('status', 'active')->get()
            ->filter(fn ($category) => count(array_intersect((array) $type, $this->categoryTypes($category))) > 0);
        $ids = [];
        foreach ($this->names($row['categories'] ?? null) as $name) {
            $ids[] = $this->resolve($parents, $name, 'categories', 'Category')->id;
        }
        $children = Category::whereIn('parent_id', $ids)->where('status', 'active')->get();
        $subIds = [];
        foreach ($this->names($row['subcategories'] ?? null) as $name) {
            $scope = $children;
            if (str_contains($name, '>')) {
                [$parentName, $name] = array_map('trim', explode('>', $name, 2));
                $parent = $this->resolve($parents->whereIn('id', $ids), $parentName, 'subcategories', 'Parent category');
                $scope = $scope->where('parent_id', $parent->id);
            }
            $subIds[] = $this->resolve($scope, $name, 'subcategories', 'Subcategory')->id;
        }
        return [array_values(array_unique($ids)), array_values(array_unique($subIds))];
    }

    private function filters(string $input, string $inputValues, array $categories, array $subcategories, string $type): array
    {
        $split = function (string $value, string $field): array {
            if (preg_match('/[;|=]/', $value)) $this->fail($field, 'Use comma-separated names only in '.$field.'. Put filter names in filters and value names in filter_values.');
            $items = array_map('trim', explode(',', $value));
            if (in_array('', $items, true)) $this->fail($field, 'Each comma-separated entry in '.$field.' must contain a name.');
            return $items;
        };
        $names = $split($input, 'filters');
        $values = $split($inputValues, 'filter_values');
        if (count($names) !== count($values)) $this->fail('filter_values', 'The number of filter_values must match the number of filters. Match names and values by position. Repeat a filter name for multiple values.');
        $available = Attribute::with('values')->where('status', 'published')->get()->filter(function ($attribute) use ($categories, $subcategories, $type) {
            $parents = $attribute->category_ids ?: array_filter([$attribute->category_id]);
            $children = $attribute->subcategory_ids ?: array_filter([$attribute->subcategory_id]);
            return (!$parents || array_intersect($parents, $categories))
                && (!$children || array_intersect($children, $subcategories))
                && ($type === 'store' || in_array($type, $attribute->types ?: [$attribute->type], true))
                && (!$attribute->auto_expires || !$attribute->end_date || $attribute->end_date->endOfDay()->isFuture());
        });
        $selections = [];
        foreach ($names as $index => $name) {
            $attribute = $this->resolve($available, $name, 'filters', 'Filter');
            try {
                $valueId = $this->resolve($attribute->values, $values[$index], 'filter_values', 'Filter value', 'value')->id;
            } catch (ValidationException $exception) {
                $this->fail('filter_values', 'Filter "'.$attribute->name.'": '.implode(' ', $exception->errors()['filter_values']));
            }
            $selected = $selections[$attribute->id]['value_ids'] ?? [];
            $selections[$attribute->id] = ['attribute_id' => $attribute->id, 'value_ids' => array_values(array_unique([...$selected, $valueId]))];
        }
        return array_values($selections);
    }

    private function organization(array $row, Request $actor): array
    {
        $stores = User::where('role', 'organization')->get();
        if ($this->duplicate($stores, $row['organization_name'], 'organization_name') || $this->duplicate($stores, $row['organization_name'], 'username')) {
            return $this->skipped('A store with this name already exists. Existing stores are not changed or approved.');
        }
        Validator::make($row, ['phone' => ['required', 'string', 'min:6', 'max:30']])->validate();
        $phone = $this->phoneKey($row['phone']);
        if ($phone === '') $this->fail('phone', 'Enter a phone number as text.');
        if (User::whereNotNull('phone')->get(['phone'])->contains(fn ($user) => $this->phoneKey($user->phone) === $phone)) {
            $this->fail('phone', 'This phone number is already assigned to an account.');
        }
        [$categories, $subcategories] = $this->classifications($row, 'store');
        $filters = $this->filters($row['filters'], $row['filter_values'], $categories, $subcategories, 'store');
        // Match the offer/event quick-create modal's automatic event parent categories.
        $eventParents = Category::whereNull('parent_id')->where('status', 'active')->get()
            ->filter(fn ($category) => in_array('event', $this->categoryTypes($category), true))->pluck('id')->all();
        $data = array_diff_key($row, array_flip(['area_name', 'parent_organization_name', 'is_online', 'subcategories', 'filters', 'filter_values']));
        foreach (['store_tags', 'payment_methods', 'facilities', 'highlights'] as $field) {
            if (isset($row[$field])) $data[$field] = $this->names($row[$field]);
        }
        foreach (['interior_media', 'business_hours', 'catalog_sections', 'catalog_items'] as $field) {
            if (!isset($row[$field])) continue;
            try {
                $decoded = json_decode($row[$field], false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $this->fail($field, 'Enter a valid JSON array in '.$field.'. See the template guide for the format.');
            }
            if (!is_array($decoded)) $this->fail($field, 'Enter a JSON array in '.$field.', not an object or scalar.');
            $data[$field] = json_decode($row[$field], true, 512, JSON_THROW_ON_ERROR);
        }
        if (isset($row['parent_organization_name'])) {
            $data['parent_org_id'] = $this->resolve($stores->whereNull('parent_org_id'), $row['parent_organization_name'], 'parent_organization_name', 'Parent store', 'organization_name')->id;
        }
        $data['categories'] = array_values(array_unique(array_merge($categories, $eventParents)));
        $data['subcategory_ids'] = $subcategories;
        $data['store_filters'] = $filters;
        $data['isOnline'] = $this->boolean($row['is_online'] ?? 'no', 'is_online');
        $data['is_verified'] = $this->boolean($row['is_verified'] ?? 'yes', 'is_verified');
        $data['password'] = $row['password'] ?? $row['phone'];
        if (isset($row['area_name'])) $data['area_id'] = $this->resolve(Area::all(), $row['area_name'], 'area_name', 'Area')->id;
        $response = app(AdminController::class)->storeOrganization($this->request($actor, $data));
        $result = $this->saved($response, 'organization');
        if (($response->getData(true)['created'] ?? false) !== true) return $this->skipped('This store already exists.');
        $store = User::findOrFail($result['id']);
        // Creation defaults expose every applicable value. Explicit spreadsheet selections take precedence.
        if (isset($row['filters'])) $store->update(['store_filters' => $filters]);
        $organization = app(StoreOnboardingSync::class)->ensure($store);
        if ($data['is_verified']) {
            app(AdminStoreOnboardingController::class)->approve($actor, $organization);
            $result['message'] = 'Created and automatically approved.';
        } else {
            $result['message'] = 'Created and awaiting approval.';
        }
        return $result;
    }

    private function phoneKey(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        return str_starts_with($digits, '880') ? '0'.substr($digits, 3) : $digits;
    }

    private function content(string $type, array $row, Request $actor): array
    {
        $store = $this->resolve(User::where('role', 'organization')->get(), $row['organization_name'], 'organization_name', 'Store', 'organization_name');
        $model = $type === 'offer' ? Offer::class : Event::class;
        $dateField = $type === 'offer' ? 'start_date' : 'starting_date';
        foreach (['start_date', 'end_date'] as $field) {
            Validator::make($row, [$field => ['required', 'date_format:Y-m-d']], [$field.'.date_format' => 'Use YYYY-MM-DD as text for '.$field.'.'])->validate();
        }
        if ($this->duplicate($model::where('organization_id', $store->id)->whereDate($dateField, $row['start_date'])->whereDate('end_date', $row['end_date'])->get(), $row['name'])) {
            return $this->skipped('This store already has an item with the same name and dates.');
        }
        [$categories, $subcategories] = $this->classifications($row, $type);
        $filters = $this->filters($row['filters'], $row['filter_values'], $categories, $subcategories, $type);
        if ($type === 'offer') $this->validateOfferStoreSelections($store, $categories, $subcategories, $filters);
        $data = array_diff_key($row, array_flip(['organization_name', 'categories', 'subcategories', 'filters', 'filter_values', 'area_name']));
        $data['organization_id'] = $store->id;
        if ($type === 'offer') {
            foreach (['address', 'facebook_url', 'instagram_url', 'website_url', 'google_map_url'] as $field) {
                $data[$field] = $store->$field;
            }
            $data['phone_number'] = $store->phone;
        }
        $data['category_ids'] = $categories;
        $data['subcategory_ids'] = $subcategories;
        $data['attributes'] = $filters;
        $data['status'] = strtolower($row['status'] ?? 'draft');
        foreach (['images', 'banner'] as $field) if (isset($data[$field])) $data[$field] = $this->names($data[$field]);
        if ($type === 'event') {
            $data['starting_date'] = $data['start_date'];
            unset($data['start_date']);
            $data['area_id'] = isset($row['area_name']) ? $this->resolve(Area::all(), $row['area_name'], 'area_name', 'Area')->id : $store->area_id;
            $data['area_ids'] = $data['area_id'] ? [$data['area_id']] : [];
        }
        $request = $this->request($actor, $data);
        $response = $type === 'offer' ? app(OrganizationController::class)->storeOffer($request) : app(OrganizationController::class)->storeEvent($request);
        return $this->saved($response, $type);
    }

    private function validateOfferStoreSelections(User $store, array $categories, array $subcategories, array $filters): void
    {
        $assigned = array_map('strval', $store->categories ?? []);
        $allowed = Category::whereNull('parent_id')->get()->filter(fn ($category) => in_array((string) $category->id, $assigned, true)
            || collect($assigned)->contains(fn ($name) => self::normalize($name) === self::normalize($category->name)))->pluck('id')->all();
        $errors = [];
        foreach (Category::whereIn('id', array_diff($categories, $allowed))->get() as $category) {
            $errors['categories'][] = 'Category "'.$category->name.'" is not assigned to store "'.$store->organization_name.'".';
        }
        foreach (Category::whereIn('id', array_diff($subcategories, $store->subcategory_ids ?? []))->get() as $subcategory) {
            $errors['subcategories'][] = 'Subcategory "'.$subcategory->name.'" is not assigned to store "'.$store->organization_name.'".';
        }
        foreach ($filters as $selection) {
            $attribute = Attribute::with('values')->findOrFail($selection['attribute_id']);
            $stored = collect($store->store_filters ?? [])->firstWhere('attribute_id', $selection['attribute_id']);
            if (!$stored) {
                $errors['filters'][] = 'Filter "'.$attribute->name.'" is not assigned to store "'.$store->organization_name.'".';
                continue;
            }
            foreach ($attribute->values->whereIn('id', array_diff($selection['value_ids'], $stored['value_ids'] ?? [])) as $value) {
                $errors['filter_values'][] = 'Filter value "'.$value->value.'" for "'.$attribute->name.'" is not assigned to store "'.$store->organization_name.'".';
            }
        }
        if ($errors) throw ValidationException::withMessages($errors);
    }

    private function boolean(string $value, string $field): bool
    {
        return match (strtolower(trim($value))) {
            '1', 'true', 'yes' => true,
            '0', 'false', 'no' => false,
            default => $this->fail($field, 'Use yes/no, true/false, or 1/0.'),
        };
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
