<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ config('locales.supported.'.app()->getLocale().'.dir', 'ltr') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Local administrator permissions</title>
</head>
<body>
<main>
    <h1>Local administrator permissions</h1>
    <p>Active platform account IDs: {{ implode(', ', $platform_users) ?: 'None' }}.</p>
    <p>Ineligible platform account IDs: {{ implode(', ', $inactive_platform_users) ?: 'None' }}.</p>
    <table>
        <caption>Affected clinic memberships</caption>
        <thead><tr><th scope="col">Role</th><th scope="col">User ID</th><th scope="col">Membership ID</th><th scope="col">Clinic ID</th><th scope="col">Branch ID</th><th scope="col">Eligible</th></tr></thead>
        <tbody>
            @forelse ($clinic_memberships as $membership)
                <tr>
                    <td>{{ $membership['role'] }}</td>
                    <td>{{ $membership['user_id'] }}</td>
                    <td>{{ $membership['membership_id'] }}</td>
                    <td>{{ $membership['clinic_code'] }} ({{ $membership['clinic_id'] }})</td>
                    <td>{{ $membership['branch_code'] }} ({{ $membership['branch_id'] }})</td>
                    <td>{{ $membership['eligible'] ? 'Yes' : 'No' }}</td>
                </tr>
            @empty
                <tr><td colspan="6">No clinic memberships found.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
    @foreach ($matrix as $role => $proposed)
        <h2>{{ $role }}</h2>
        <p>{{ count($current[$role]) }} current grants. {{ count($proposed) }} proposed grants.</p>
        <ul>
            @foreach (array_unique([...$proposed, ...$current[$role]]) as $code)
                <li><code>{{ $code }}</code> — {{ in_array($code, $current[$role], true) ? 'Current' : 'Proposed' }}</li>
            @endforeach
        </ul>
    @endforeach
    <form method="post" action="{{ route('platform.security.administrator-baseline.store') }}">
        @csrf
        <button>Request baseline</button>
    </form>
    @if ($batch)
        <h2>Approve request</h2>
        @if ($local_password_only)
            <p role="note"><strong>Local development only:</strong> this approval uses recent password confirmation instead of email verification and MFA proof. Production authentication requirements are unchanged.</p>
        @endif
        <form method="post" action="{{ route('platform.security.administrator-baseline.approve', $batch) }}">
            @csrf
            <label>Password <input type="password" name="password" autocomplete="current-password" required></label>
            @unless ($local_password_only)
                <label>Authenticator code <input name="authenticator_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" required></label>
            @endunless
            <button>Approve baseline</button>
        </form>
        <form method="post" action="{{ route('platform.security.administrator-baseline.execute', $batch) }}">
            @csrf
            <button>Apply approved baseline</button>
        </form>
    @endif
</main>
</body>
</html>
