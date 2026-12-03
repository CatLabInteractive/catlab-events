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

namespace App\Http\Controllers\Admin;

use App\Http\Api\V1\ResourceDefinitions\CompetitionResourceDefinition;
use App\Http\Api\V1\ResourceDefinitions\Events\EventDateResourceDefinition;
use App\Http\Api\V1\ResourceDefinitions\Events\TicketCategoryResourceDefinition;
use App\Http\Api\V1\ResourceDefinitions\LiveStreamResourceDefinition;
use App\Http\Api\V1\ResourceDefinitions\PersonResourceDefinition;
use App\Http\Api\V1\ResourceDefinitions\SeriesResourceDefinition;
use App\Http\Api\V1\ResourceDefinitions\VenueResourceDefinition;
use App\Models\Event;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Order;
use App\Models\TicketCategory;
use CatLab\Charon\Collections\ResourceCollection;
use CatLab\Charon\Enums\Action;
use CatLab\Charon\Interfaces\ResourceDefinition;
use CatLab\Charon\Interfaces\Context as ContextContract;
use CatLab\Charon\Models\RESTResource;
use CatLab\CharonFrontend\Models\Table\ResourceAction;
use CatLab\Laravel\Table\Table;
use GuzzleHttp\Client;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PDF;

/**
 * Class EventController
 * @package App\Http\Controllers\Admin
 */
class EventController extends BaseAdminController
{
    /**
     * @param $path
     * @param $controller
     * @param string $modelId
     */
    public static function routes($path, $controller, $modelId = 'id')
    {
        self::traitRoutes($path, $controller, $modelId);
    }

    public function __construct()
    {
        parent::__construct();

        // Relationship columns on the event tables link to the related
        // resource's own admin page.
        $this->setChildController(TicketCategoryResourceDefinition::class, TicketCategoryController::class);
        $this->setChildController(EventDateResourceDefinition::class, EventDateController::class);
        $this->setChildController(VenueResourceDefinition::class, VenueController::class);
        $this->setChildController(CompetitionResourceDefinition::class, CompetitionController::class);
        $this->setChildController(SeriesResourceDefinition::class, SeriesController::class);
        $this->setChildController(LiveStreamResourceDefinition::class, LiveStreamController::class);
        $this->setChildController(PersonResourceDefinition::class, PeopleController::class);

        // The long event form, in sections.
        $this->addFieldGroup('Tickets en inschrijving', [ 'registration', 'max_tickets', 'requires_team', 'team_size', 'price_teaser', 'vat_percentage', 'include_ticket_fee' ]);
        $this->addFieldGroup('Afbeeldingen', [ 'logo', 'poster' ]);
        $this->addFieldGroup('Mensen', [ 'producers', 'authors', 'presenters', 'musicians', 'technicians' ]);
        $this->addFieldGroup('Koppelingen', [ 'fb_event_id', 'uitdb_event_id', 'quizwitz_campaign_id', 'livestream', 'livestream_url' ]);

        // Pages of their own, shown as tabs of the event.
        $tabs = [
            'waitinglist' => [ 'Wachtlijst', 'Admin\WaitingListController@index' ],
            'guests' => [ 'Gasten', 'Admin\GuestRegistrationController@index' ],
            'emails' => [ 'E-mails', 'Admin\EventEmailController@index' ],
        ];
        foreach ($tabs as $key => [ $label, $action ]) {
            $this->addTab($key, $label, function (Request $request, RESTResource $event) use ($action) {
                return action($action, [ 'event' => $event->getIdentifiers()->getValues()[0]->getValue() ]);
            });
        }
    }

    /**
     * The exports live in an Export menu on the event page.
     */
    protected function getPageActions(Request $request, string $action, ?RESTResource $resource = null): array
    {
        $actions = parent::getPageActions($request, $action, $resource);
        if ($action !== Action::VIEW || !$resource) {
            return $actions;
        }

        $id = $resource->getIdentifiers()->getValues()[0]->getValue();
        $exports = [
            'exportMembers' => 'Email csv',
            'exportSales' => 'Teams',
            'exportSalesTimeline' => 'Historiek registraties',
            'exportClearing' => 'Clearing',
        ];

        $items = [];
        foreach ($exports as $method => $label) {
            $items[] = [ 'label' => $label, 'url' => action('Admin\EventController@' . $method, [ 'id' => $id ]) ];
        }

        array_unshift($actions, [ 'label' => 'Export', 'style' => 'secondary', 'items' => $items ]);
        return $actions;
    }

    /**
     * @return \App\Http\Api\V1\Controllers\Events\EventController
     * @throws \CatLab\Charon\Exceptions\ResourceException
     */
    public function createApiController()
    {
        return new \App\Http\Api\V1\Controllers\Events\EventController();
    }

    public static function getRouteIdParameterName(): string
    {
        return 'id';
    }

    public static function getApiRouteIdParameterName(): string
    {
        return \App\Http\Api\V1\Controllers\Events\EventController::RESOURCE_ID;
    }

    /**
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        // Newest first, unless the user picked a sort from a column header.
        if (!$request->query->has('sort')) {
            $request->query->set('sort', '!id');
        }

        return parent::index($request);
    }

    /**
     * @param Request $request
     * @param ResourceCollection $collection
     * @param ResourceDefinition $resourceDefinition
     * @param ContextContract $context
     * @return Table
     */
    public function getTableForResourceCollection (
        Request $request,
        ResourceCollection $collection,
        ResourceDefinition $resourceDefinition,
        ContextContract $context
    ): Table {
        return $this->traitGetTableForResourceCollection($request, $collection, $resourceDefinition, $context);
    }

    protected function getRouteParameters(Request $request, $method)
    {
        return [
            'event' => $request->route(self::getRouteIdParameterName())
        ];
    }

    /**
     * Get any parameters that might be required by the controller.
     * @param Request $request
     * @param $method
     * @return array
     */
    protected function getApiControllerParameters(Request $request, $method)
    {
        switch ($method) {
            case Action::INDEX:
            case Action::CREATE:
                return [
                    'organisation' => \Request::user()->getActiveOrganisation()->id
                ];

                break;
        }
    }

    /**
     * Get any parameters that might be required by the controller.
     * @param Request $request
     * @param $method
     * @return array
     */
    protected function getAuthorizeParameters(Request $request, $method)
    {
        switch ($method) {
            case Action::INDEX:
            case Action::CREATE:
                return [
                    \Request::user()->getActiveOrganisation()
                ];

                break;
        }
    }

    /**
     * @param $eventId
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     * @throws \Exception
     */
    public function exportMembers($eventId)
    {
        /** @var Event $event */
        $event = $this->findEditableEvent($eventId);

        $ticketCategories = $event->getTicketCategoriesChronologically();

        $out = [];
        foreach ($ticketCategories as $ticketCategory) {
            foreach ($ticketCategory->attendees()->get() as $group) {
                /** @var Group $v */

                foreach ($group->members as $member) {
                    /** @var GroupMember $member */
                    if ($member->user) {
                        $out[] = [
                            $ticketCategory->id,
                            $ticketCategory->name,
                            $member->user->email,
                            $event->getAttendeeName($group),
                            $member->getName()
                        ];
                    }
                }
            }

            // Guests have no account; include the address the admin entered.
            $guestOrders = $event->orders()
                ->accepted()
                ->where('is_guest', '=', true)
                ->whereNotNull('guest_email')
                ->where('ticket_category_id', '=', $ticketCategory->id)
                ->get();

            foreach ($guestOrders as $order) {
                /** @var Order $order */
                $out[] = [
                    $ticketCategory->id,
                    $ticketCategory->name,
                    $order->guest_email,
                    $order->group ? $event->getAttendeeName($order->group) : null,
                    $order->guest_name
                ];
            }
        }

        return $this->outputCsv(
            Str::slug($event->name) . '-emails',
            ['ticketCategoryId', 'ticketCategory', 'email', 'team', 'username'],
            $out
        );
    }

    /**
     * @param $eventId
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function exportSales($eventId)
    {
        /** @var Event $event */
        $event = $this->findEditableEvent($eventId);
        list ($columns, $out) = $this->prepareExportSales($event);

        return $this->outputCsv(
            Str::slug($event->name) . '-payments',
            $columns,
            $out
        );
    }

    public function exportSalesTimeline($eventId)
    {
        /** @var Event $event */
        $event = $this->findEditableEvent($eventId);
        list ($columns, $out) = $this->prepareExportSalesOverTime($event);

        return $this->outputCsv(
            Str::slug($event->name) . '-salesOverTime',
            $columns,
            $out
        );
    }

    public function exportClearing($eventId)
    {
        /** @var Event $event */
        $event = $this->findEditableEvent($eventId);
        list ($columns, $teams, $sumTotal, $columnsSum) = $this->prepareExportSales($event, true);

        $organisation = $event->organisation;

        $data = [
            'event' => $event,
            'columns' => $columns,
            'rows' => $teams,
            'totals' => $columnsSum,
            'total' => $sumTotal,
            'organisation' => $organisation
        ];

        if (\Request::get('pdf') === '0') {
            return view('pdf.clearing', $data);
        }

        $pdf = PDF
            ::loadView('pdf.clearing', $data)
            ->setPaper('a4', 'landscape');

        return $pdf->download('catlab-clearing-' . $event->id . '-' . Str::slug($event->name) . '.pdf');
    }

    /**
     * @param Event $event
     * @param bool $toMoney
     * @return array
     */
    protected function prepareExportSales(Event $event, $toMoney = false)
    {
        $orders = $event->orders()->accepted()->get();

        $columns = [
            'Id',
            'Reference',
            'Date',
            'Ticket Category',
            'Group name',
            'Email address',
            'Ticket category',
            'Total paid'
        ];

        $sumTotal = 0;
        $columnsSum = [];
        $columnsSum['Total paid'] = 0;

        $columnData = [];
        foreach ($orders as $order) {
            /** @var Order $order */

            $data = $order->getOrderData(true);

            $total = $data ? $data['price'] : 0;

            $tmp = [
                'Id' => $order->id,
                'Reference' => $data ? $data['reference'] : '',
                'Date' => $order->created_at->format('Y-m-d H:i:s'),
                'Ticket Category' => $order->ticketCategory->name,
                'Group name' => $order->group ? $event->getAttendeeName($order->group) : ($order->isGuest() ? $order->guest_name : null),
                'Email address' => $order->user ? $order->user->email : $order->guest_email,
                'Total paid' => $toMoney ? toMoney($total) : $total
            ];

            $index = 0;
            $columnNames = ['Ticket', 'Costs'];

            // items and pricing
            if ($data) {
                foreach ($data['items'] as $item) {

                    if (!isset($columnNames[$index])) {
                        break;
                    }

                    $column = $columnNames[$index];
                    $vatColumn = $column . ' VAT';

                    if (!in_array($column, $columns)) {
                        $columns[] = $column;
                        $columnsSum[$column] = 0;
                    }

                    if (!in_array($vatColumn, $columns)) {
                        $columns[] = $vatColumn;
                        $columnsSum[$vatColumn] = 0;
                    }

                    $price = $item['amount'] * $item['price'];
                    $vat = $item['amount'] * $item['vat'];

                    $tmp[$column] = $toMoney ? toMoney($price) : $price;
                    $columnsSum[$column] += $price;

                    $tmp[$vatColumn] = $toMoney ? toMoney($vat) : $vat;
                    $columnsSum[$vatColumn] += $vat;

                    $index++;
                }
            }

            $columnData[] = $tmp;

            $sumTotal += $total;
            $columnsSum['Total paid'] += $total;
        }

        $out = [];
        foreach ($columnData as $v) {
            $r = [];
            foreach ($columns as $c) {
                $r[$c] = isset($v[$c]) ? $v[$c] : null;
            }
            $out[] = $r;
        }

        if ($toMoney) {
            foreach ($columnsSum as $k => $v) {
                $columnsSum[$k] = toMoney($v);
            }
        }

        return [
            $columns,
            $out,
            $sumTotal,
            $columnsSum
        ];
    }

    /**
     * @param Event $event
     * @return array
     * @throws \Exception
     */
    protected function prepareExportSalesOverTime(Event $event)
    {
        $orders = $event
            ->orders()
            ->accepted()
            ->getQuery()
            ->select([
                \DB::raw('DATE(created_at) AS date'),
                \DB::raw('COUNT(id) AS sales')
            ])
            ->groupBy(\DB::raw('DATE(created_at)'))
            ->orderBy(\DB::raw('DATE(created_at)'))
            ->get()
        ;
        $columns = [
            'Date',
            'Sales',
            'Sum'
        ];

        if (count($orders) === 0) {
            return [];
        }

        $date = new \DateTime($orders->first()->date);
        $orders = $orders->keyBy('date');

        $out = [];
        $sum = 0;

        while ($date < $event->startDate) {

            $sales = $orders->get($date->format('Y-m-d'));
            if ($sales !== null) {
                $sales = $sales->sales;
            } else {
                $sales = 0;
            }

            $sum += $sales;
            $out[] = [
                $date->format('Y-m-d'),
                $sales,
                $sum
            ];

            $date->add(new \DateInterval('P1D'));
        }

        return [
            $columns,
            $out
        ];
    }

    /**
     * @param $name
     * @param $columns
     * @param $data
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    protected function outputCsv($name, $columns, $data)
    {
        $headers = [
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Content-type'        => 'text/csv',
            'Content-Disposition' => 'attachment; filename=' . $name . '.csv',
            'Expires'             => '0',
            'Pragma'              => 'public'
        ];

        return \Response::stream(
            function() use ($columns, $data) {
                $out = fopen('php://output', 'w');
                //fputcsv($out, $columns);

                foreach($data as $line)
                {
                    fputcsv($out, $line);
                }
                fclose($out);
            },
            200,
            $headers
        );
    }

    /**
     * An event of an organisation the user administers; 404 otherwise.
     * @param $eventId
     * @return Event
     */
    private function findEditableEvent($eventId)
    {
        $event = Event::findOrFail($eventId);
        if (!\Auth::user() || !\Auth::user()->can('edit', $event)) {
            abort(404);
        }
        return $event;
    }
}
