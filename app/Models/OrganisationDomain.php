<?php
/**
 * CatLab Events - Event ticketing system
 * Copyright (C) 2017 Thijs Van der Schaeghe
 * CatLab Interactive bvba, Gent, Belgium
 * http://www.catlab.eu/
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

namespace App\Models;

use CatLab\Charon\Laravel\Database\Model;

/**
 * A host name an organisation's site answers on. Which organisation a
 * request belongs to is looked up by its host here (Organisation::
 * getFromDomainOrFirst), and with seo.canonical_redirect on, requests on
 * the other domains of an organisation are 301'd to the one is_canonical.
 * The front page of such a domain goes to home_path when it has one.
 * Written through App\Services\OrganisationDomains.
 *
 * Class OrganisationDomain
 * @package App\Models
 */
class OrganisationDomain extends Model
{
    protected $fillable = [ 'domain', 'is_canonical', 'home_path' ];

    protected $casts = [
        'is_canonical' => 'boolean',
    ];

    /**
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function organisation()
    {
        return $this->belongsTo(Organisation::class);
    }
}
