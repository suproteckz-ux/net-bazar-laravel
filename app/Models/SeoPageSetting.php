<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SeoPageSetting extends Model
{
    protected $table      = 'seo_page_settings';
    protected $primaryKey = 'page_key';
    protected $keyType    = 'string';
    public    $incrementing = false;

    protected $fillable = [
        'page_key',
        'seo_title',
        'meta_description',
        'h1',
        'intro_text',
    ];
}
