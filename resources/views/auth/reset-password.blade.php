<x-guest-layout>
    @php($oldCode = is_array(old('code')) ? implode('', old('code')) : (string) old('code', ''))
    <section x-data="{
        otp: @js($oldCode),
        seconds: Math.max(0, Math.floor((new Date(@js($expiresAt)).getTime() - Date.now()) / 1000)),
        init() {
            this.timer = setInterval(() => { if (this.seconds > 0) this.seconds--; else clearInterval(this.timer); }, 1000);
        },
        get timeLeft() { return `${Math.floor(this.seconds / 60)}:${String(this.seconds % 60).padStart(2, '0')}`; },
        get digits() { return [...this.$el.querySelectorAll('[data-code-digit]')]; },
        moveNext(event, index) {
            const input = event.target;
            input.value = input.value.replace(/[^a-z0-9]/gi, '').slice(-1).toUpperCase();
            this.otp = this.digits.map(item => item.value).join('');
            if (input.value && index < 5) this.digits[index + 1].focus();
        },
        moveBack(event, index) {
            if (event.key === 'Backspace' && !event.target.value && index > 0) this.digits[index - 1].focus();
        },
        pasteCode(event) {
            const value = event.clipboardData.getData('text').replace(/[^a-z0-9]/gi, '').slice(0, 6).toUpperCase();
            if (!value) return;
            event.preventDefault();
            this.digits.forEach((input, index) => input.value = value[index] || '');
            this.otp = value;
            this.digits[Math.min(value.length, 5)].focus();
        },
        timer: null
    }" x-init="init()" class="w-full">
        <h1 class="text-2xl font-semibold text-gray-900">Verifica tu correo</h1>
        <p class="mt-2 text-sm text-gray-600">Escribe el código que enviamos a <strong>{{ $maskedEmail }}</strong>.</p>

        @if (session('status'))
            <p class="recovery-status mt-3" role="status">{{ session('status') }}</p>
        @endif
        @if ($errors->any())
            <div class="form-errors" role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif

        <p class="mt-5 text-sm text-gray-600" role="timer" aria-live="polite">
            <span x-show="seconds > 0">El código vence en <strong x-text="timeLeft"></strong>.</span>
            <span x-show="seconds === 0">El código venció. Solicita uno nuevo.</span>
        </p>
        <form class="login-form" method="POST" action="{{ route('password.otp.verify') }}">
            @csrf
            <input type="hidden" name="email" value="{{ old('email', $email ?? '') }}">
            <fieldset>
                <legend class="mb-2 text-sm font-medium text-gray-700">Código de 6 caracteres</legend>
                <div class="grid grid-cols-6 gap-2" role="group" aria-label="Código de verificación">
                    @foreach (range(0, 5) as $index)
                        <input data-code-digit name="code[]" type="text" inputmode="text" maxlength="1" autocomplete="{{ $index === 0 ? 'one-time-code' : 'off' }}"
                            aria-label="Carácter {{ $index + 1 }} de 6" class="w-full rounded-lg border border-gray-300 p-3 text-center text-lg font-semibold uppercase focus:border-blue-600 focus:ring-2 focus:ring-blue-200"
                            value="{{ str($oldCode)->substr($index, 1) }}"
                            @input="moveNext($event, {{ $index }})" @keydown="moveBack($event, {{ $index }})" @paste="pasteCode($event)">
                    @endforeach
                </div>
            </fieldset>
            <button class="primary" type="submit">Verificar código</button>
        </form>
        <form method="POST" action="{{ route('password.otp.resend') }}" class="mt-4 text-center">
            @csrf
            <input type="hidden" name="email" value="{{ old('email', $email ?? '') }}">
            <button type="submit" class="text-sm font-medium text-blue-700 underline">Enviar un nuevo código</button>
        </form>
        <p class="mt-3 text-center text-sm text-gray-600"><a href="{{ route('password.request') }}">Cambiar correo</a></p>
    </section>
</x-guest-layout>
