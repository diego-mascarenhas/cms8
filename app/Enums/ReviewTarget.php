<?php

namespace App\Enums;

use App\Models\Contact;
use App\Models\Domain;
use App\Models\Enterprise;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Product;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceSync;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

enum ReviewTarget: string
{
    case Client = 'client';
    case Contact = 'contact';
    case Project = 'project';
    case Service = 'service';
    case Subscription = 'subscription';
    case Hosting = 'hosting';
    case Invoice = 'invoice';
    case Product = 'product';
    case Order = 'order';

    /** @return class-string<Model> */
    public function model(): string
    {
        return match ($this)
        {
            self::Client => Enterprise::class,
            self::Contact => Contact::class,
            self::Project => Project::class,
            self::Service => Service::class,
            self::Subscription => ServiceSync::class,
            self::Hosting => Domain::class,
            self::Invoice => Invoice::class,
            self::Product => Product::class,
            self::Order => Order::class,
        };
    }

    public static function forModel(Model $model): self
    {
        foreach (self::cases() as $type)
        {
            $class = $type->model();
            if ($model instanceof $class)
            {
                return $type;
            }
        }

        throw new \InvalidArgumentException('Unsupported review target.');
    }

    public function label(): string
    {
        return match ($this)
        {
            self::Client => 'Cliente',
            self::Contact => 'Contacto',
            self::Project => 'Proyecto',
            self::Service => 'Servicio',
            self::Subscription => 'Suscripción',
            self::Hosting => 'Hosting',
            self::Invoice => 'Factura',
            self::Product => 'Producto',
            self::Order => 'Pedido',
        };
    }

    public static function constrainToTeam(Builder $query, int $teamId): void
    {
        match ($query->getModel()::class)
        {
            Service::class => $query->whereHas('client', fn (Builder $client): Builder => $client->where('team_id', $teamId)),
            Domain::class => $query->whereHas('server', fn (Builder $server): Builder => $server->where('team_id', $teamId)),
            default => $query->where('team_id', $teamId),
        };
    }

    public function availableTo(User $user): bool
    {
        return match ($this)
        {
            self::Subscription, self::Invoice => $user->can('access-billing-modules'),
            self::Hosting => $user->can('access-infrastructure-modules'),
            self::Product, self::Order => $user->can('viewAny', $this->model()),
            default => true,
        };
    }

    public static function canView(User $user, Model $target): bool
    {
        return self::forModel($target)->availableTo($user)
            && ($target instanceof ServiceSync || $target instanceof Domain || $user->can('view', $target));
    }

    public function title(Model $target): string
    {
        $name = match ($this)
        {
            self::Subscription => $target->clientFacingName(),
            self::Contact => trim($target->name.' '.$target->surname),
            self::Service => $target->description,
            self::Hosting => $target->domain,
            self::Invoice => $target->number,
            self::Order => $target->order_number,
            default => $target->name,
        };

        return $name ?: $this->label().' #'.$target->id;
    }

    public function url(Model $target): string
    {
        if ($this === self::Subscription)
        {
            $client = $target->enterprise;
            if ($client && (int) $client->team_id === (int) $target->team_id && auth()->user()->can('view', $client))
            {
                return route('client.show', ['id' => $client->id, 'review_subscription' => $target->id]).'#clientSubscriptionsBlock';
            }

            return route('subscription.index', ['review_subscription' => $target->id]);
        }

        return route(match ($this)
        {
            self::Hosting => 'domain.show',
            self::Invoice => $target->isBuyOperation() ? 'expense.edit' : 'invoice.show',
            default => $this->value.'.show',
        }, $target->id);
    }
}
