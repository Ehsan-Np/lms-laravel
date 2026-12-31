<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LibraryCopy extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'organization_id', 'book_id', 'barcode', 'status'];

    public function book()
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function loans()
    {
        return $this->hasMany(LibraryLoan::class, 'book_copy_id');
    }
}
