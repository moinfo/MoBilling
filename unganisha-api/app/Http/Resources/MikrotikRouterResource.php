<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MikrotikRouterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'name'              => $this->name,
            'client_id'         => $this->client_id,
            'client_name'       => $this->whenLoaded('client', fn () => $this->client?->name),
            'plans_count'       => $this->when($this->plans_count !== null, fn () => $this->plans_count),
            'host'              => $this->host,
            'local_login_host'  => $this->local_login_host,
            'api_port'          => $this->api_port,
            'username'          => $this->username,
            'use_tls'           => (bool) $this->use_tls,
            'payment_mode'      => $this->payment_mode,
            'is_active'         => (bool) $this->is_active,
            'alert_on_status_change' => (bool) $this->alert_on_status_change,
            'last_tested_at'    => $this->last_tested_at,
            'last_test_status'  => $this->last_test_status,
            'last_test_message' => $this->last_test_message,
            'created_at'        => $this->created_at,
        ];
    }
}
