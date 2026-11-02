<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DossierStatusLog extends Model
{
    protected $fillable = ['dossier_id', 'from_status', 'to_status', 'changed_by', 'note'];
}