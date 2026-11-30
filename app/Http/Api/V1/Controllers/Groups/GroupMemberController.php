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

namespace App\Http\Api\V1\Controllers\Groups;

use App\Http\Api\V1\Controllers\Base\ResourceController;
use App\Http\Api\V1\ResourceDefinitions\Groups\GroupMemberResourceDefinition;
use App\Exceptions\Groups\InvitationException;
use App\Models\Group;
use App\Models\GroupMember;
use App\Services\TeamInvitations;
use CatLab\Charon\Laravel\Exceptions\CharonHttpException;
use CatLab\Charon\Collections\RouteCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Class GroupMemberController
 * @package App\Http\Api\V1\Controllers
 */
class GroupMemberController extends ResourceController
{
    const RESOURCE_DEFINITION = GroupMemberResourceDefinition::class;
    const RESOURCE_ID = 'member';
    const PARENT_RESOURCE_ID = 'group';

    use \CatLab\Charon\Laravel\Controllers\ChildCrudController;

    /**
     * @param RouteCollection $routes
     * @throws \CatLab\Charon\Exceptions\InvalidContextAction
     */
    public static function setRoutes(RouteCollection $routes)
    {
        $routes->childResource(
            static::RESOURCE_DEFINITION,
            'groups/{' . self::PARENT_RESOURCE_ID . '}/members',
            'groups',
            'Groups\GroupMemberController',
            [
                'id' => self::RESOURCE_ID,
                'parentId' => self::PARENT_RESOURCE_ID
            ]
        )->tag('groups');
    }

    /**
     * @param Request $request
     * @return Relation
     */
    public function getRelationship(Request $request): Relation
    {
        /** @var Group $group */
        $group = $this->getParent($request);
        return $group->members();
    }

    /**
     * @param Request $request
     * @return Model
     */
    public function getParent(Request $request): Model
    {
        $parentId = $request->route(self::PARENT_RESOURCE_ID);
        return Group::findOrFail($parentId);
    }


    /**
     * @return string
     */
    public function getRelationshipKey(): string
    {
        return self::PARENT_RESOURCE_ID;
    }

    /**
     * Called before saveEntity
     */
    protected function beforeSaveEntity(Request $request, GroupMember $member, $isNew = false)
    {
        $parent = $this->getParent($request);
        $member->group()->associate($parent);

        // An edit (a role change) must not re-run the rules against the
        // row's own address, reset its token or mail it again.
        if (!$isNew) {
            return $member;
        }

        if ($member->email) {
            $member->email = trim($member->email);
            try {
                app(TeamInvitations::class)->guard($parent, $member->email);
            } catch (InvitationException $e) {
                throw $this->toHttpException($e);
            }
        }

        $member->token = Str::random(12);

        return $member;
    }

    /**
     * Called after saveEntity
     * @param Request $request
     * @param \Illuminate\Database\Eloquent\Model $entity
     * @return Model
     */
    protected function afterSaveEntity(Request $request, \Illuminate\Database\Eloquent\Model $entity, $isNew = false)
    {
        if ($isNew && $entity->email && filter_var($entity->email, FILTER_VALIDATE_EMAIL)) {
            // saveEntity() wraps us in a transaction, so throwing here rolls
            // the member back: the inviter sees why and can try again later.
            try {
                app(TeamInvitations::class)->send($entity, \Auth::getUser());
            } catch (InvitationException $e) {
                throw $this->toHttpException($e);
            }
        }

        return $entity;
    }

    /**
     * @param InvitationException $e
     * @return CharonHttpException
     */
    private function toHttpException(InvitationException $e): CharonHttpException
    {
        switch ($e->reason) {
            case InvitationException::RATE_LIMITED:
                return new CharonHttpException(
                    429,
                    'Je hebt in korte tijd te veel uitnodigingen verstuurd. Probeer het over een uur opnieuw.',
                    $e
                );

            case InvitationException::LIMIT:
                return new CharonHttpException(
                    422,
                    'Er staan al ' . TeamInvitations::MAX_OPEN . ' uitnodigingen open voor dit team. Wacht tot iemand reageert of trek een uitnodiging in.',
                    $e
                );

            case InvitationException::DUPLICATE:
                return new CharonHttpException(
                    422,
                    'Dit e-mailadres is al uitgenodigd of is al lid van dit team.',
                    $e
                );

            default:
                return new CharonHttpException(
                    503,
                    'De uitnodiging kon niet verstuurd worden. Probeer het later opnieuw.',
                    $e
                );
        }
    }
}
