<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LibraryBook extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id', 'organization_id', 'title', 'author', 'publisher', 'isbn', 'subject', 'grade_level',
        'language', 'description', 'status', 'created_by',
    ];

    public function organization()
    {
        return $this->belongsTo(Organization::class);
    }

    public function copies()
    {
        return $this->hasMany(LibraryCopy::class, 'book_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
