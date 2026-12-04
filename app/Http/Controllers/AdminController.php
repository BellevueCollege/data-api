<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Socialite;
use SocialiteProviders\Azure\User as AzureUser;
use App\Models\Client;
use App\Models\User;



class AdminController extends Controller
{
    public function __construct()
    {
        //$this->middleware('auth:admin', ['except' => 'admin.login']); //->except(['admin/login','admin/logout']);
    }

    public function index()
    {
        $client_data = Client::all();
        //dd($client_data);
        return view('admin.index', ['data' => $client_data ]);
    }

    public function loginShow()
    {
        if ( Auth::check() ) {
            return redirect('admin');
        }
        return view('admin.login');
    }

    public function loginPost(Request $request)
    {
        $this->validate($request, [
            'samaccountname'    => 'required',
            'password' => 'required',
        ]);

        $req_creds = $request->only('samaccountname', 'password');
        if ( Auth::guard('admin')->attempt($req_creds) ) {
            // Passed so send to admin dashboard!
            return redirect('admin');
        }
        
        // Failed so send back to login
        return redirect('admin')->withErrors('Your username or password is incorrect. Or you may not be in the correct group to have authorization to this dashboard.');

    }

    /**
     * Finish the Entra sign-in and start an admin session for members of the admin group.
     *
     * @return \Illuminate\Http\RedirectResponse
     * @throws \Symfony\Component\HttpKernel\Exception\HttpException When the account is not an admin.
     */
    public function loginCallback()
    {
        // Read the Entra account once: every later lookup exchanges the code again and may return another account.
        $azureUser = Socialite::driver('azure')->user();

        if ( ! $this->isAdminGroupMember($azureUser) ) {
            Log::warning(sprintf("Admin sign-in refused for Entra account %s", $azureUser->getId()));
            abort(403, 'Your account is not authorized to use this dashboard.');
        }

        $user = User::updateOrCreate([
            'azure_id' => $azureUser->getId(),
        ], [
            'name' => $azureUser->getName(),
            'email' => $azureUser->getEmail(),
        ]);

        Auth::guard('admin')->login($user);
        return redirect()->route('admin.index');
    }

    /**
     * Check that the ID token from this sign-in names the same account as the Graph
     * profile and lists the configured admin group in its groups claim.
     *
     * @param AzureUser $azureUser
     * @return bool
     */
    private function isAdminGroupMember(AzureUser $azureUser): bool
    {
        $adminGroup = config('dataapi.admin_group');
        if ( empty($adminGroup) ) {
            return false;
        }

        $claims = $this->readIdTokenClaims($azureUser->accessTokenResponseBody['id_token'] ?? null);

        // The groups claim belongs to the token's account (oid); the profile belongs to the Graph account (id).
        $tokenAccountId = $claims['oid'] ?? null;
        if ( ! is_string($tokenAccountId) || $tokenAccountId !== $azureUser->getId() ) {
            return false;
        }

        $groups = $claims['groups'] ?? [];
        return is_array($groups) && in_array($adminGroup, $groups, true);
    }

    /**
     * Decode the claims of an ID token.
     *
     * The signature is not checked because the token came straight from the Entra token
     * endpoint over TLS in exchange for this sign-in's code (OpenID Connect Core 3.1.3.7).
     *
     * @param mixed $idToken
     * @return array
     */
    private function readIdTokenClaims($idToken): array
    {
        $segments = is_string($idToken) ? explode('.', $idToken) : [];
        if ( count($segments) !== 3 ) {
            return [];
        }

        $payload = base64_decode(strtr($segments[1], '-_', '+/'), true);
        $claims = is_string($payload) ? json_decode($payload, true) : null;
        return is_array($claims) ? $claims : [];
    }

    public function logout(Request $request) {
        Auth::guard('admin')->logout();
        return redirect('admin/login');
    }

    public function deleteClient($id){

        //delete client
        try { 
            Client::destroy($id);
            Log::info(sprintf("Client %d deleted", $id));
        } catch ( \Exception $e ) {
            Log::error($e->getMessage());
            return redirect()->back()->withError("There was an error while deleting the client.");
        }

        return redirect()->back()->withSuccess('Client successfully deleted.');
    }

    public function addClientShow() {
        // Get available permissions
        $permissions = config('permissions');
        return view('admin.addclient', compact('permissions')); 
    }

    public function addClientPost(Request $request) {

        $this->validate($request, [
            'clientname'  => 'required', 
            'clienturl'   => 'required'
        ]);

        $form_input = $request->only('clientname', 'clienturl', 'permissions');

        $new_clientkey = Client::generateClientKey();

        $newclient = new Client;
        $newclient->clientname = $form_input['clientname'];
        $newclient->clienturl = $form_input['clienturl'];
        $newclient->clientid = Client::generateClientID();
        $newclient->password = Hash::make($new_clientkey);
        $newclient->created_by = Auth::id();

        try { 
            $newclient->save();

            // Sync permissions after the client is saved
            if (isset($form_input['permissions'])) {
                $newclient->syncPermissionsByName($form_input['permissions']);
            } else {
                $newclient->syncPermissionsByName([]);
            }
        }
        catch ( \Exception $e ) {
            return redirect()->back()->withError("There was an error while adding the client.");
        }

        return view('admin.addclient')->with('success', true)
            ->with('clientname', $newclient->clientname)
            ->with('clientid', $newclient->clientid)
            ->with('clientkey', $new_clientkey)
            ->with('set_permissions', $form_input['permissions'] ?? []);
    }

    /**
     * Edit an existing client
     * 
     * @param Request $request
     * @param int $id
     * @return \Illuminate\View\View
     */
    public function updateClient(Request $request, $id)
    {
        // Get available permissions
        $permissions = config('permissions');
        
        // Get the client to edit
        $client = Client::findOrFail($id);
        
        return view('admin.updateclient', compact('client', 'permissions'));
    }

    public function updateClientPut(Request $request, $id)
    {
        $this->validate($request, [
            'clientname' => 'required',
            'clienturl' => 'required|url'
        ]);

        $form_input = $request->only('clientname', 'clienturl', 'permissions');
        
        try {
            // Find the existing client
            $client = Client::findOrFail($id);
            
            // Update client details
            $client->clientname = $form_input['clientname'];
            $client->clienturl = $form_input['clienturl'];
            $client->save();

            // Sync permissions
            if (isset($form_input['permissions'])) {
                $client->syncPermissionsByName($form_input['permissions']);
            } else {
                $client->syncPermissionsByName([]);
            }

            return redirect()
                ->route('admin.client.update', ['id' => $id])
                ->with('success', 'Client updated successfully.');

        } catch (\Exception $e) {
            Log::error('Error updating client: ' . $e->getMessage());
            return redirect()
                ->back()
                ->withInput()
                ->withError('There was an error while updating the client.');
        }
    }
}
