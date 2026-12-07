<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\Extension;
use App\Models\UserLogin;
use App\Models\User;
use Illuminate\Foundation\Auth\AuthenticatesUsers;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Laravel\Socialite\Facades\Socialite;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */

    protected $username;

    /**
     * Create a new controller instance.
     *
     * @return void
     */


    public function __construct()
    {
        $this->username = $this->findUsername();
    }



    public function login(Request $request)
    {

        $validator = $this->validateLogin($request);

        if ($validator->fails()) {
            return response()->json([
                'code' => 422,
                'type' => 'error',
                'status' => 'validation_error',
                'message' => 'Please provide valid login details.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $credentials = $request->only([$this->username, 'password']);
        if (!Auth::attempt($credentials)) {
            $message = 'The username/email or password is incorrect.';

            return response()->json([
                'code' => 401,
                'type' => 'error',
                'status' => 'unauthorized',
                'message' => $message,
                'errors' => [
                    'credentials' => [$message],
                ],
            ], 401);
        }

        $user = User::findOrFail(Auth::id());
        if ((int) $user->status === 0) {
            $user->tokens()->delete();
            $notify[] = 'Your account has been deactivated';
            return response()->json([
                'code'=>200,
                'status'=>'ok',
                'message'=>['success'=>$notify],
            ]);
        }

        $tokenResult = DB::transaction(function () use ($user) {
            $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $lockedUser->tokens()->delete();
            $newToken = $lockedUser->createToken('auth_token');
            $lockedUser->latest_api_token_id = $newToken->accessToken->id;
            $lockedUser->save();
            return $newToken->plainTextToken;
        });

        $this->authenticated($request,$user);
        $response[] = 'Login Succesfull';
        return response()->json([
            'code'=>200,
            'status'=>'ok',
            'message'=>['success'=>$response],
            'data'=>[
                'user' => User::find(Auth::id()),
                'accessToken'=>$tokenResult,
                'token_type'=>'Bearer'
            ]
        ],200);


    }

    public function findUsername()
    {
        $login = request()->input('username');

        $fieldType = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';
        request()->merge([$fieldType => $login]);
        return $fieldType;
    }

    public function username()
    {
        return $this->username;
    }

    protected function validateLogin(Request $request)
    {
        $validation_rule = [
            $this->username() => 'required|string',
            'password' => 'required|string',
        ];

        $validate = Validator::make($request->all(),$validation_rule);
        return $validate;

    }

    public function logout()
    {
        auth()->user()->tokens()->delete();

        $notify[] = 'Logout Succesfull';
        return response()->json([
            'code'=>200,
            'status'=>'ok',
            'message'=>['success'=>$notify],
        ]);
    }

    public function authenticated(Request $request, $user = null)
    {
        if (!$user) {
            $user = auth()->user();
        }

        if (!$user) {
            return;
        }

        if ((int)$user->status === 0) {
            $user->tokens()->delete();
            $notify[] = 'Your account has been deactivated';
            return response()->json([
                'code'=>200,
                'status'=>'ok',
                'message'=>['success'=>$notify],
            ]);
        }

        $user->tv = $user->ts == 1 ? 0 : 1;
        $user->save();
        $ip = request()->ip() ?? @$_SERVER["REMOTE_ADDR"] ?? '127.0.0.1';
        $exist = UserLogin::where('user_ip',$ip)->first();
        $userLogin = new UserLogin();
        if ($exist) {
            $userLogin->longitude =  $exist->longitude;
            $userLogin->latitude =  $exist->latitude;
            $userLogin->city =  $exist->city;
            $userLogin->country_code = $exist->country_code;
            $userLogin->country =  $exist->country;
        }else{
            $info = json_decode(json_encode(getIpInfo()), true);
            $userLogin->longitude =  @implode(',',$info['long']);
            $userLogin->latitude =  @implode(',',$info['lat']);
            $userLogin->city =  @implode(',',$info['city']);
            $userLogin->country_code = @implode(',',$info['code']);
            $userLogin->country =  @implode(',', $info['country']);
        }

        $userAgent = osBrowser();
        $userLogin->user_id = $user->id;
        $userLogin->user_ip =  $ip;

        $userLogin->browser = @$userAgent['browser'];
        $userLogin->os = @$userAgent['os_platform'];
        $userLogin->save();
    }

    public function handleGoogleCallback(Request $request)
    {
        try {
            $googleId = null;
            $email = null;
            $name = null;
            $avatar = null;

            // 1. Check if token or ID token is provided from mobile app
            if ($request->has('token') || $request->has('id_token')) {
                $token = $request->input('token') ?? $request->input('id_token');
                try {
                    $googleUser = Socialite::driver('google')->userFromToken($token);
                    $googleId = $googleUser->getId();
                    $email = $googleUser->getEmail();
                    $name = $googleUser->getName();
                    $avatar = $googleUser->getAvatar();
                } catch (\Throwable $th) {
                    $googleId = $request->input('google_id');
                    $email = $request->input('email');
                    $name = $request->input('name');
                    $avatar = $request->input('avatar');
                }
            } else if ($request->has('email') || $request->has('google_id')) {
                // Direct payload from mobile SDK
                $googleId = $request->input('google_id');
                $email = $request->input('email');
                $name = $request->input('name');
                $avatar = $request->input('avatar');
            } else {
                // Standard Socialite Web OAuth callback
                $googleUser = Socialite::driver('google')->user();
                $googleId = $googleUser->getId();
                $email = $googleUser->getEmail();
                $name = $googleUser->getName();
                $avatar = $googleUser->getAvatar();
            }

            if (empty($email) && empty($googleId)) {
                return response()->json([
                    'code' => 422,
                    'status' => 'error',
                    'message' => ['error' => ['Invalid Google authentication details provided.']],
                ], 422);
            }

            // Check if user exists with google_id
            $user = null;
            if (!empty($googleId)) {
                $user = User::where('google_id', $googleId)->first();
            }

            // Check if user exists with email
            if (!$user && !empty($email)) {
                $user = User::where('email', $email)->first();
                if ($user) {
                    $user->update([
                        'google_id' => $googleId ?? $user->google_id,
                        'avatar' => $avatar ?? $user->avatar,
                    ]);
                }
            }

            // Create new user if not found
            if (!$user) {
                $user = User::create([
                    'firstname' => $this->extractFirstName($name ?? ''),
                    'lastname' => $this->extractLastName($name ?? ''),
                    'username' => $this->generateUsername($email ?? 'user' . rand(1000, 9999)),
                    'email' => $email,
                    'google_id' => $googleId,
                    'avatar' => $avatar,
                    'password' => Hash::make(uniqid()),
                    'email_verified_at' => now(),
                    'status' => 1,
                    'ev' => 1,
                    'sv' => 1,
                    'ts' => 0,
                    'tv' => 1,
                    'theme' => 'basic',
                ]);
            }

            if ((int) $user->status === 0) {
                $user->tokens()->delete();
                return response()->json([
                    'code' => 403,
                    'status' => 'error',
                    'message' => ['error' => ['Your account has been deactivated']],
                ], 403);
            }

            // Issue Sanctum Token
            $tokenResult = DB::transaction(function () use ($user) {
                $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
                $lockedUser->tokens()->delete();
                $newToken = $lockedUser->createToken('auth_token');
                $lockedUser->latest_api_token_id = $newToken->accessToken->id;
                $lockedUser->save();
                return $newToken->plainTextToken;
            });

            $this->authenticated($request, $user);

            return response()->json([
                'code' => 200,
                'status' => 'ok',
                'message' => ['success' => ['Google login successful']],
                'data' => [
                    'user' => User::find($user->id),
                    'accessToken' => $tokenResult,
                    'token_type' => 'Bearer'
                ]
            ], 200);

        } catch (\Throwable $e) {
            return response()->json([
                'code' => 500,
                'status' => 'error',
                'message' => ['error' => ['Something went wrong with Google authentication: ' . $e->getMessage()]],
            ], 500);
        }
    }

    private function extractFirstName($fullName)
    {
        $nameParts = explode(' ', trim($fullName));
        return $nameParts[0] ?? '';
    }

    private function extractLastName($fullName)
    {
        $nameParts = explode(' ', trim($fullName));
        if (count($nameParts) > 1) {
            array_shift($nameParts);
            return implode(' ', $nameParts);
        }
        return '';
    }

    private function generateUsername($email)
    {
        $baseUsername = explode('@', $email)[0];
        $username = preg_replace('/[^a-zA-Z0-9]/', '', $baseUsername);

        $count = 1;
        $originalUsername = $username;

        while (User::where('username', $username)->exists()) {
            $username = $originalUsername . $count;
            $count++;
        }

        return $username;
    }

}
