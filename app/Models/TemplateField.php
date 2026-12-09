<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TemplateField extends Model
{
    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'template_id',
        'scope',
        'movement_type',
        'field_key',
        'action_key',
        'field_name',
        'label',
        'field_type',
        'input_type',
        'required',
        'is_required',
        'allow_multiple',
        'is_repeatable',
        'options',
        'options_source',
        'options_json',
        'gate_rule',
        'sort_order',
        'is_active',
        'replaced_by',
    ];

    /**
     * The attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'required'       => 'boolean',
            'is_required'    => 'boolean',
            'allow_multiple' => 'boolean',
            'is_repeatable'  => 'boolean',
            'is_active'      => 'boolean',
            'options'        => 'array',
            'options_json'   => 'array',
            'sort_order'     => 'integer',

            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Get the report template that owns this field.
     */
    public function reportTemplate(): BelongsTo
    {
        return $this->belongsTo(
            ReportTemplate::class,
            'template_id'
        );
    }

    /**
     * Get all report values for this template field.
     */
    public function reportValues(): HasMany
    {
        return $this->hasMany(ReportValue::class);
    }

    /**
     * Get all report photos associated with this photo slot template field.
     */
    public function photos(): HasMany
    {
        return $this->hasMany(ReportPhoto::class, 'template_field_id');
    }
}