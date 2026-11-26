<?php

namespace App\Models\Booking;

use App\Models\Staff;
use App\Models\Ecommerce\StoreLocation;
use App\Traits\LogsActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;

class BookingService extends Model
{
    use LogsActivity;

    protected $fillable = [
        'name', 'cn_name', 'service_type', 'description', 'image_path', 'linked_booking_product_id', 'service_price', 'price', 'price_mode', 'price_range_min', 'price_range_max', 'is_package_eligible', 'allow_photo_upload', 'duration_min', 'deposit_amount', 'buffer_min', 'is_active', 'sort_order', 'rules_json',
    ];

    protected $appends = [
        'image_url',
    ];

    protected $casts = [
        'rules_json' => 'array',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'service_type' => 'string',
        'is_package_eligible' => 'boolean',
        'allow_photo_upload' => 'boolean',
        'service_price' => 'decimal:2',
        'price' => 'decimal:2',
        'price_mode' => 'string',
        'price_range_min' => 'decimal:2',
        'price_range_max' => 'decimal:2',
    ];



    public function questions()
    {
        return $this->hasMany(BookingServiceQuestion::class, 'booking_service_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function questionPresets()
    {
        return $this->belongsToMany(
            BookingQuestionPreset::class,
            'booking_service_question_presets',
            'booking_service_id',
            'booking_question_preset_id'
        )->withPivot('sort_order')->withTimestamps()->orderByPivot('sort_order');
    }

    public function categories()
    {
        return $this->belongsToMany(
            BookingServiceCategory::class,
            'booking_service_category_service',
            'booking_service_id',
            'booking_service_category_id',
        )->withPivot('sort_order')->withTimestamps();
    }

    public function primarySlots()
    {
        return $this->hasMany(BookingServicePrimarySlot::class, 'booking_service_id')->orderBy('sort_order')->orderBy('start_time');
    }

    public function allowedStaffs()
    {
        return $this->belongsToMany(Staff::class, 'booking_service_staff', 'service_id', 'staff_id')
            ->withTimestamps()
            ->wherePivot('is_active', true);
    }

    public function allowedStaffsAt(int $storeLocationId)
    {
        return $this->belongsToMany(Staff::class, 'booking_service_staff', 'service_id', 'staff_id')
            ->withTimestamps()
            ->wherePivot('is_active', true)
            ->wherePivot('store_location_id', $storeLocationId)
            ->where('staffs.is_active', true)
            ->whereHas('storeLocations', fn ($locations) => $locations->whereKey($storeLocationId));
    }

    public function linkedBookingProduct()
    {
        return $this->belongsTo(BookingProduct::class, 'linked_booking_product_id');
    }

    public function storeLocations()
    {
        return $this->belongsToMany(StoreLocation::class, 'booking_service_store_location')->withTimestamps();
    }

    /**
     * The shared catalogue eligibility rule for a concrete operational Branch.
     */
    public function scopeEligibleAtBranch(Builder $query, int $storeLocationId): Builder
    {
        return $query
            ->where('is_active', true)
            ->whereHas('storeLocations', fn (Builder $locations) => $locations
                ->where('store_locations.id', $storeLocationId));
    }

    public function isAvailableAt(int $storeLocationId): bool
    {
        return $this->storeLocations()->whereKey($storeLocationId)->exists();
    }

    public function isStaffAllowed(int $staffId, ?int $storeLocationId = null): bool
    {
        if ($storeLocationId !== null) {
            return $this->allowedStaffsAt($storeLocationId)->where('staffs.id', $staffId)->exists();
        }

        return $this->allowedStaffs()->where('staffs.id', $staffId)->exists();
    }

    public function getImageUrlAttribute(): ?string
    {
        if (! $this->image_path) {
            return null;
        }

        if (filter_var($this->image_path, FILTER_VALIDATE_URL)) {
            return $this->image_path;
        }

        return Storage::disk('public')->url(ltrim($this->image_path, '/'));
    }
}
