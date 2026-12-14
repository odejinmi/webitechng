<?php

namespace App\Http\Controllers\Admin\Auth;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AdminPasswordReset;
use Illuminate\Foundation\Auth\SendsPasswordResetEmails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class ForgotPasswordController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Password Reset Controller
    |--------------------------------------------------------------------------
    |
    | This controller is responsible for handling password reset emails and
    | includes a trait which assists in sending these notifications from
    | your application to your users. Feel free to explore this trait.
    |
     */

    use SendsPasswordResetEmails;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        $this->middleware('admin.guest');
    }

    /**
     * Display the form to request a password reset link.
     *
     * @return \Illuminate\Http\Response
     */
    public function showLinkRequestForm()
    {
        $pageTitle = 'Account Recovery';
        $activeTemplate = checkTemplate();
        $data['activeTemplate'] = $activeTemplate;
        $data['activeTemplateTrue'] = checkTemplate(true);
        return view('admin.auth.passwords.email', $data, compact('pageTitle'));
    }

    /**
     * Get the broker to be used during password reset.
     *
     * @return \Illuminate\Contracts\Auth\PasswordBroker
     */
    public function broker()
    {
        return Password::broker('admins');
    }

    public function sendResetCodeEmail(Request $request)
    {
        $this->validate($request, [
            'email' => 'required|email',
        ]);

        $admin = Admin::where('email', $request->email)->first();

        if (!$admin) {
            session()->put('pass_res_mail', $request->email);
            return to_route('admin.password.code.verify');
        }

        $code                           = verificationCode(6);
        $adminPasswordReset             = new AdminPasswordReset();
        $adminPasswordReset->email      = $admin->email;
        $adminPasswordReset->token      = $code;
        $adminPasswordReset->created_at = now();
        $adminPasswordReset->save();

        $adminIpInfo  = getIpInfo();
        $adminBrowser = osBrowser();
        notify($admin, 'PASS_RESET_CODE', [
            'code'             => $code,
            'operating_system' => $adminBrowser['os_platform'],
            'browser'          => $adminBrowser['browser'],
            'ip'               => $adminIpInfo['ip'],
            'time'             => $adminIpInfo['time'],
        ], ['email'], "bc",false);

        $email = $admin->email;
        session()->put('pass_res_mail', $email);

        return to_route('admin.password.code.verify');
    }

    public function codeVerify()
    {
        $pageTitle = 'Verify Code';
        $email     = session()->get('pass_res_mail');

        if (!$email) {
            $notify[] = ['error', 'Oops! session expired'];
            return to_route('admin.password.reset')->withNotify($notify);
        }
        $activeTemplate = checkTemplate();
        $data['activeTemplate'] = $activeTemplate;
        $data['activeTemplateTrue'] = checkTemplate(true);

        return view('admin.auth.passwords.code_verify',$data, compact('pageTitle', 'email'));
    }

    public function verifyCode(Request $request)
    {
        $this->validate($request, [
            'r1' => 'required',
            'r2' => 'required',
            'r3' => 'required',
            'r4' => 'required',
            'r5' => 'required',
            'r6' => 'required',
        ]);

        $code = $request->r1.$request->r2.$request->r3.$request->r4.$request->r5.$request->r6;
        $email = session()->get('pass_res_mail');

        if (!$email) {
            $notify[] = ['error', 'Oops! Session expired'];
            return to_route('admin.password.reset')->withNotify($notify);
        }

        $resetToken = AdminPasswordReset::where('token', $code)
            ->where('email', $email)
            ->where('status', \App\Constants\Status::ENABLE)
            ->where('created_at', '>=', now()->subMinutes(15))
            ->first();

        if (!$resetToken) {
            $notify[] = ['error', 'Invalid or expired verification code.'];
            return back()->withNotify($notify);
        }

        $notify[] = ['success', 'You can change your password.'];
        return to_route('admin.password.reset.form', $code)->withNotify($notify);
    }
}
