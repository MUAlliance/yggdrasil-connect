<?php

namespace LittleSkin\YggdrasilConnect\Controllers;

use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use GuzzleHttp\Client;
use GuzzleHttp\Promise;

use LittleSkin\YggdrasilConnect\Models\Profile;
use LittleSkin\YggdrasilConnect\Models\UUID;

class UnionProfileController extends Controller
{
    public function render(Request $request)
    {
        $players = auth()->user()->players;
        $promisesDup = [];
        $promisesSelf = [];
        $client = new Client(['timeout' => 5.0, 'headers' => ['X-Union-Member-Key' => option('union_member_key')]]);
        foreach ($players as $player) {
            $profile = Profile::createFromPlayer($player);
            $promisesDup[] = $client->requestAsync('GET', option('union_api_root') . '/profile/unmapped/byname/' . urlencode($profile->name));
            $promisesSelf[] = $client->requestAsync('GET', option('union_api_root') . '/profile/detail/' . $profile->uuid);
        }
        if (class_exists('Promise::Utils')) {
            $responsesDup = Promise\Utils::unwrap($promisesDup);
            $responsesSelf = Promise\Utils::unwrap($promisesSelf);
        } else {
            /* Deprecated and removed in latest Guzzle Promise */
            $responsesDup = Promise\unwrap($promisesDup);
            $responsesSelf = Promise\unwrap($promisesSelf);
        }
        $profiles = [];
        foreach ($responsesDup as $key => $response) {
            $profiles[] = ['dup_name' => json_decode($response->getBody(), true)];
        }

        foreach ($responsesSelf as $key => $response) {
            $profiles[$key]['self'] = json_decode($response->getBody(), true);
            $profiles[$key]['dup_name'] = collect($profiles[$key]['dup_name'])->keyBy('internal_id')->except($profiles[$key]['self']['internal_id'])->diffKeys(collect($profiles[$key]['self']['bind'])->keyBy('internal_id'));
        }

        return view('LittleSkin\\YggdrasilConnect::union', ['profiles' => $profiles, 'servers' => json_decode(option('union_server_list')), 'union_api_root' => option('union_api_root')]);
    }

    public function bind(Request $request)
    {
        $uuid = $this->ownedUuid($request->input('uuid'));
        $response = Http::timeout(5.0)->withHeaders(['X-Union-Member-Key' => option('union_member_key')])
            ->post(option('union_api_root') . '/profile/bind', ["uuid" => $uuid]);
        if ($response->ok()) {
            return ['token' => $response->json()['token']];
        }
        return response($response->body(), $response->status())->header('Content-Type', $response->header('Content-Type'));
    }

    public function unbind(Request $request)
    {
        $uuid = $this->ownedUuid($request->input('uuid'));
        $response = Http::timeout(5.0)->withHeaders(['X-Union-Member-Key' => option('union_member_key')])
            ->post(option('union_api_root') . '/profile/unbind', ["uuid" => $uuid]);
        if ($response->ok()) {
            return;
        }
        return response($response->body(), $response->status())->header('Content-Type', $response->header('Content-Type'));
    }

    public function bindTo(Request $request)
    {
        $uuid = $this->ownedUuid($request->input('uuid'));
        $response = Http::timeout(5.0)->withHeaders(['X-Union-Member-Key' => option('union_member_key')])
            ->post(option('union_api_root') . '/profile/bindto', ["uuid" => $uuid, "token" => $request->input('token')]);
        if ($response->ok()) {
            return;
        }
        return response($response->body(), $response->status())->header('Content-Type', $response->header('Content-Type'));
    }

    public function requestRemapUUID(Request $request)
    {
        $response = Http::timeout(5.0)->withHeaders(['X-Union-Member-Key' => option('union_member_key')])
            ->post(option('union_api_root') . '/profile/remapuuid', ["me" => $request->input('me'), "target" => $request->input('target')]);
        if ($response->ok()) {
            return;
        }
        return response($response->body(), $response->status())->header('Content-Type', $response->header('Content-Type'));
    }

    private function ownedUuid($uuid)
    {
        if (!is_string($uuid)) {
            abort(403);
        }

        $uuid = strtolower(str_replace('-', '', $uuid));
        $owned = UUID::where('uuid', $uuid)
            ->whereHas('player', function ($query) {
                $query->where('uid', auth()->user()->uid);
            })
            ->exists();

        if (!$owned) {
            abort(403);
        }

        return $uuid;
    }
}
