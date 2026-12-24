import React, { useState, useEffect } from 'react';
import { Link, Navigate, useNavigate, useSearchParams } from 'react-router-dom';
import Logo from '../components/ui/Logo';
import Input from '../components/ui/Input';
import Button from '../components/ui/Button';
import { useAuth } from '../context/AuthContext';
import { useCustomerAuth } from '../context/CustomerAuthContext';
import { useToast } from '../context/ToastContext';
import { unifiedLogin, customerRegister, customerRequestRegisterOtp, customerRequestResetOtp, customerResetPassword } from '../api/endpoints';
import { LockKeyhole, Mail, Phone, UserRound, ShieldCheck, ArrowLeft } from 'lucide-react';

export default function LoginPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const navigate = useNavigate();

  const { isAuthenticated: isAdmin, loading: adminLoading, setAdminSession } = useAuth();
  const { customer, loading: customerLoading, setCustomerSession } = useCustomerAuth();
  const { error: showError, success } = useToast();

  // Mode: 'login' (default) | 'register'
  const [mode, setMode] = useState(
    searchParams.get('mode') === 'register' ? 'register' : 'login'
  );

  const [submitting, setSubmitting] = useState(false);

  // Form states
  const [loginEmail, setLoginEmail] = useState('');
  const [loginPassword, setLoginPassword] = useState('');

  const [registerForm, setRegisterForm] = useState({
    name: '',
    email: '',
    whatsapp: '',
    password: '',
    confirmPassword: '',
  });
  const [fieldErrors, setFieldErrors] = useState({});
  const [otpStep, setOtpStep] = useState('form'); // 'form' | 'otp'
  const [otpCode, setOtpCode] = useState('');
  const [otpCooldown, setOtpCooldown] = useState(0);
  const [devOtpHint, setDevOtpHint] = useState(null);

  // Forgot Password states
  const [forgotStep, setForgotStep] = useState('email'); // 'email' | 'reset'
  const [forgotEmail, setForgotEmail] = useState('');
  const [forgotOtp, setForgotOtp] = useState('');
  const [forgotPassword, setForgotPassword] = useState('');
  const [forgotConfirmPassword, setForgotConfirmPassword] = useState('');
  const [forgotCooldown, setForgotCooldown] = useState(0);
  const [forgotDevOtp, setForgotDevOtp] = useState(null);

  useEffect(() => {
    if (otpCooldown <= 0) return;
    const timer = setInterval(() => {
      setOtpCooldown((prev) => (prev <= 1 ? 0 : prev - 1));
    }, 1000);
    return () => clearInterval(timer);
  }, [otpCooldown]);

  useEffect(() => {
    if (forgotCooldown <= 0) return;
    const timer = setInterval(() => {
      setForgotCooldown((prev) => (prev <= 1 ? 0 : prev - 1));
    }, 1000);
    return () => clearInterval(timer);
  }, [forgotCooldown]);

  // ── Loading guard ──
  if (adminLoading || customerLoading) {
    return (
      <div className="min-h-screen bg-sidebar flex items-center justify-center">
        <div className="text-xs font-display font-bold text-white/60 uppercase tracking-widest">
          Memuat...
        </div>
      </div>
    );
  }

  // ── Redirect if already authenticated ──
  if (isAdmin) return <Navigate to="/admin" replace />;
  if (customer) return <Navigate to="/" replace />;

  const switchMode = (nextMode) => {
    setMode(nextMode);
    setFieldErrors({});
    setOtpStep('form');
    setOtpCode('');
    setDevOtpHint(null);
    setForgotStep('email');
    setForgotOtp('');
    setForgotPassword('');
    setForgotConfirmPassword('');
    setForgotDevOtp(null);
    if (nextMode === 'forgot') {
      setForgotEmail((prev) => prev || loginEmail);
    }
    setSearchParams(nextMode === 'register' ? { mode: 'register' } : {});
  };

  const handleRegisterChange = (e) => {
    const { name, value } = e.target;
    setRegisterForm((prev) => ({ ...prev, [name]: value }));
    setFieldErrors((prev) => ({ ...prev, [name]: null }));
  };

  // ── Submit Login Tunggal (Admin & User) ──
  const handleLoginSubmit = async (e) => {
    e.preventDefault();
    setSubmitting(true);
    setFieldErrors({});

    try {
      const res = await unifiedLogin(loginEmail.trim(), loginPassword);

      if (res?.data?.role === 'admin') {
        setAdminSession(res.data.admin, res.data.csrf_token);
        success('Login berhasil. Selamat datang, Admin!');
        navigate('/admin', { replace: true });
      } else if (res?.data?.role === 'customer') {
        setCustomerSession(res.data.customer, res.data.csrf_token);
        success('Login berhasil. Selamat datang!');
        navigate('/', { replace: true });
      } else {
        throw new Error('Respon login tidak dikenali.');
      }
    } catch (err) {
      if (err.fields && Object.keys(err.fields).length > 0) {
        setFieldErrors(err.fields);
      } else {
        showError(err.message || 'Email atau kata sandi tidak cocok.');
      }
    } finally {
      setSubmitting(false);
    }
  };

  // ── Langkah 1: Kirim Kode OTP Pendaftaran ──
  const handleRequestOtp = async (e) => {
    if (e) e.preventDefault();
    const errors = {};
    if (!registerForm.name.trim()) errors.name = 'Nama wajib diisi.';
    if (!registerForm.whatsapp.trim()) errors.whatsapp = 'Nomor WhatsApp wajib diisi.';
    if (registerForm.password.length < 8) errors.password = 'Kata sandi minimal 8 karakter.';
    if (registerForm.password !== registerForm.confirmPassword) {
      errors.confirmPassword = 'Konfirmasi kata sandi tidak sama.';
    }
    if (!registerForm.email.trim()) errors.email = 'Email wajib diisi.';

    if (Object.values(errors).some(Boolean)) {
      setFieldErrors(errors);
      return;
    }

    setSubmitting(true);
    setFieldErrors({});
    try {
      const res = await customerRequestRegisterOtp({
        name: registerForm.name.trim(),
        email: registerForm.email.trim(),
        whatsapp: registerForm.whatsapp.trim(),
        password: registerForm.password,
      });
      setOtpStep('otp');
      setOtpCooldown(res?.data?.cooldown_seconds || 60);
      setDevOtpHint(res?.data?.dev_otp || null);
      success(res?.data?.message || 'Kode OTP berhasil dikirim ke email Anda.');
    } catch (err) {
      if (err.fields && Object.keys(err.fields).length > 0) {
        setFieldErrors(err.fields);
      } else {
        showError(err.message || 'Gagal mengirim kode OTP.');
      }
    } finally {
      setSubmitting(false);
    }
  };

  // ── Langkah 2: Verifikasi OTP & Buat Akun Pelanggan Baru ──
  const handleRegisterSubmit = async (e) => {
    e.preventDefault();
    const cleanOtp = otpCode.replace(/\D/g, '');
    if (cleanOtp.length !== 6) {
      setFieldErrors({ otp_code: 'Masukkan 6 digit kode OTP.' });
      return;
    }

    setSubmitting(true);
    setFieldErrors({});
    try {
      const payload = {
        name: registerForm.name.trim(),
        email: registerForm.email.trim(),
        whatsapp: registerForm.whatsapp.trim(),
        password: registerForm.password,
        otp_code: cleanOtp,
      };
      const res = await customerRegister(payload);
      if (res?.data?.customer) {
        setCustomerSession(res.data.customer, res.data.csrf_token);
      }
      success('Akun berhasil diverifikasi dan dibuat. Selamat datang!');
      navigate('/', { replace: true });
    } catch (err) {
      if (err.fields && Object.keys(err.fields).length > 0) {
        setFieldErrors(err.fields);
      } else {
        showError(err.message || 'Verifikasi OTP gagal. Silakan periksa kembali kode Anda.');
      }
    } finally {
      setSubmitting(false);
    }
  };

  // ── Lupa Kata Sandi: Langkah 1 (Kirim OTP) ──
  const handleRequestResetOtp = async (e) => {
    if (e) e.preventDefault();
    const cleanEmail = forgotEmail.trim();
    if (!cleanEmail) {
      setFieldErrors({ email: 'Email wajib diisi.' });
      return;
    }

    setSubmitting(true);
    setFieldErrors({});
    try {
      const res = await customerRequestResetOtp({ email: cleanEmail });
      setForgotStep('reset');
      setForgotCooldown(res?.data?.cooldown_seconds || 60);
      setForgotDevOtp(res?.data?.dev_otp || null);
      success(res?.data?.message || 'Kode OTP reset kata sandi telah dikirim ke email Anda.');
    } catch (err) {
      if (err.fields && Object.keys(err.fields).length > 0) {
        setFieldErrors(err.fields);
      } else {
        showError(err.message || 'Gagal mengirim kode OTP reset kata sandi.');
      }
    } finally {
      setSubmitting(false);
    }
  };

  // ── Lupa Kata Sandi: Langkah 2 (Verifikasi OTP & Simpan Kata Sandi Baru) ──
  const handleResetPasswordSubmit = async (e) => {
    e.preventDefault();
    const cleanOtp = forgotOtp.replace(/\D/g, '');
    const errors = {};
    if (cleanOtp.length !== 6) errors.otp_code = 'Masukkan 6 digit kode OTP.';
    if (forgotPassword.length < 8) errors.password = 'Kata sandi baru minimal 8 karakter.';
    if (forgotPassword !== forgotConfirmPassword) {
      errors.confirmPassword = 'Konfirmasi kata sandi tidak sama.';
    }
    if (Object.keys(errors).length > 0) {
      setFieldErrors(errors);
      return;
    }

    setSubmitting(true);
    setFieldErrors({});
    try {
      const res = await customerResetPassword({
        email: forgotEmail.trim(),
        otp_code: cleanOtp,
        password: forgotPassword,
      });
      success(res?.data?.message || 'Kata sandi berhasil diperbarui. Silakan masuk.');
      const updatedEmail = forgotEmail.trim();
      setLoginEmail(updatedEmail);
      setLoginPassword('');
      switchMode('login');
    } catch (err) {
      if (err.fields && Object.keys(err.fields).length > 0) {
        setFieldErrors(err.fields);
      } else {
        showError(err.message || 'Gagal memperbarui kata sandi.');
      }
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="min-h-screen bg-sidebar flex flex-col items-center justify-center p-4">
      <div className="bg-white max-w-md w-full border border-neutral-300 shadow-2xl rounded-sm overflow-hidden">
        {/* ── Header ── */}
        <div className="text-center pt-8 pb-5 px-8 border-b border-neutral-100">
          <div className="inline-block mb-3">
            <Logo size="lg" to="/" />
          </div>
          <p className="text-xs font-display font-bold uppercase tracking-widest text-muted-text mt-1">
            Portal Masuk Akun
          </p>
        </div>

        {/* ── Tab Switcher: Masuk vs Buat Akun ── */}
        <div className="grid grid-cols-2 border-b border-neutral-200">
          <button
            type="button"
            onClick={() => switchMode('login')}
            className={`py-3.5 text-xs font-bold uppercase tracking-widest transition-colors border-b-2 ${
              mode === 'login'
                ? 'border-brand text-brand bg-brand-light'
                : 'border-transparent text-muted-text hover:text-ink'
            }`}
          >
            Masuk
          </button>
          <button
            type="button"
            onClick={() => switchMode('register')}
            className={`py-3.5 text-xs font-bold uppercase tracking-widest transition-colors border-b-2 ${
              mode === 'register'
                ? 'border-brand text-brand bg-brand-light'
                : 'border-transparent text-muted-text hover:text-ink'
            }`}
          >
            Buat Akun
          </button>
        </div>

        {/* ── Content Area ── */}
        <div className="p-6 sm:p-8">
          {mode === 'login' ? (
            /* ════════ SATU FORM LOGIN UNTUK SEMUA (ADMIN & USER) ════════ */
            <>
              <div className="text-center mb-6">
                <h1 className="font-display text-2xl font-extrabold uppercase text-ink">
                  Masuk Akun
                </h1>
                <p className="text-xs text-muted-text mt-1.5 leading-relaxed">
                  Gunakan email dan kata sandi Anda untuk masuk ke sistem.
                </p>
              </div>

              <form onSubmit={handleLoginSubmit} className="space-y-4">
                <Input
                  label="Email"
                  type="email"
                  autoComplete="email"
                  required
                  icon={Mail}
                  placeholder="nama@email.com"
                  value={loginEmail}
                  onChange={(e) => setLoginEmail(e.target.value)}
                  error={fieldErrors.email}
                />

                <Input
                  label="Kata Sandi"
                  type="password"
                  autoComplete="current-password"
                  required
                  icon={LockKeyhole}
                  placeholder="••••••••"
                  value={loginPassword}
                  onChange={(e) => setLoginPassword(e.target.value)}
                  error={fieldErrors.password}
                />

                <div className="flex justify-end -mt-2">
                  <button
                    type="button"
                    onClick={() => switchMode('forgot')}
                    className="text-xs font-semibold text-brand hover:underline"
                  >
                    Lupa kata sandi?
                  </button>
                </div>

                <Button type="submit" variant="primary" fullWidth loading={submitting}>
                  Masuk
                </Button>
              </form>

              <div className="mt-6 text-center text-xs text-muted-text border-t border-neutral-100 pt-4">
                Belum punya akun?{' '}
                <button
                  type="button"
                  onClick={() => switchMode('register')}
                  className="font-bold text-brand hover:underline"
                >
                  Daftar di sini
                </button>
              </div>
            </>
          ) : mode === 'forgot' ? (
            /* ════════ FORM LUPA KATA SANDI PELANGGAN ════════ */
            <>
              <div className="text-center mb-6">
                <h1 className="font-display text-2xl font-extrabold uppercase text-ink">
                  Lupa Kata Sandi
                </h1>
                <p className="text-xs text-muted-text mt-1.5 leading-relaxed">
                  {forgotStep === 'email'
                    ? 'Masukkan email akun pelanggan Anda untuk menerima kode OTP reset kata sandi.'
                    : 'Masukkan kode OTP dari email dan buat kata sandi baru Anda.'}
                </p>
              </div>

              {forgotStep === 'email' ? (
                <form onSubmit={handleRequestResetOtp} className="space-y-4">
                  <Input
                    label="Email Terdaftar"
                    type="email"
                    autoComplete="email"
                    required
                    icon={Mail}
                    placeholder="nama@email.com"
                    value={forgotEmail}
                    onChange={(e) => {
                      setForgotEmail(e.target.value);
                      setFieldErrors((prev) => ({ ...prev, email: null }));
                    }}
                    error={fieldErrors.email}
                  />

                  <Button type="submit" variant="primary" fullWidth loading={submitting} icon={ShieldCheck}>
                    Kirim Kode OTP
                  </Button>
                </form>
              ) : (
                <form onSubmit={handleResetPasswordSubmit} className="space-y-4">
                  <div className="p-3.5 bg-neutral-50 border border-neutral-200 rounded-sm text-xs text-neutral-700 leading-relaxed">
                    Kode OTP 6 digit telah dikirim ke{' '}
                    <strong className="text-ink">{forgotEmail}</strong>.
                  </div>

                  {forgotDevOtp && (
                    <div className="p-3 bg-amber-50 border border-amber-200 rounded-sm text-xs text-amber-900">
                      <span className="font-bold block">Mode Lokal (SMTP belum diatur):</span>
                      Kode OTP uji coba Anda: <strong className="font-mono text-sm tracking-widest">{forgotDevOtp}</strong>
                    </div>
                  )}

                  <Input
                    label="Kode OTP (6 Digit)"
                    type="text"
                    inputMode="numeric"
                    maxLength={6}
                    required
                    icon={ShieldCheck}
                    placeholder="000000"
                    value={forgotOtp}
                    onChange={(e) => {
                      setForgotOtp(e.target.value.replace(/\D/g, '').slice(0, 6));
                      setFieldErrors((prev) => ({ ...prev, otp_code: null }));
                    }}
                    error={fieldErrors.otp_code}
                    className="font-mono text-center tracking-[0.4em] text-lg font-bold"
                  />

                  <Input
                    label="Kata Sandi Baru"
                    type="password"
                    autoComplete="new-password"
                    required
                    icon={LockKeyhole}
                    placeholder="Minimal 8 karakter"
                    value={forgotPassword}
                    onChange={(e) => {
                      setForgotPassword(e.target.value);
                      setFieldErrors((prev) => ({ ...prev, password: null }));
                    }}
                    error={fieldErrors.password}
                  />

                  <Input
                    label="Ulangi Kata Sandi Baru"
                    type="password"
                    autoComplete="new-password"
                    required
                    icon={LockKeyhole}
                    placeholder="Ulangi kata sandi baru"
                    value={forgotConfirmPassword}
                    onChange={(e) => {
                      setForgotConfirmPassword(e.target.value);
                      setFieldErrors((prev) => ({ ...prev, confirmPassword: null }));
                    }}
                    error={fieldErrors.confirmPassword}
                  />

                  <Button type="submit" variant="primary" fullWidth loading={submitting}>
                    Simpan Kata Sandi Baru
                  </Button>

                  <div className="flex items-center justify-between pt-2 text-xs">
                    <button
                      type="button"
                      onClick={() => {
                        setForgotStep('email');
                        setForgotOtp('');
                        setFieldErrors({});
                      }}
                      className="inline-flex items-center gap-1 text-muted-text hover:text-ink font-medium"
                    >
                      <ArrowLeft className="w-3.5 h-3.5" />
                      Ganti Email
                    </button>

                    <button
                      type="button"
                      disabled={forgotCooldown > 0 || submitting}
                      onClick={() => handleRequestResetOtp()}
                      className={`font-bold ${
                        forgotCooldown > 0
                          ? 'text-neutral-400 cursor-not-allowed'
                          : 'text-brand hover:underline'
                      }`}
                    >
                      {forgotCooldown > 0 ? `Kirim Ulang (${forgotCooldown}d)` : 'Kirim Ulang OTP'}
                    </button>
                  </div>
                </form>
              )}

              <div className="mt-6 text-center text-xs text-muted-text border-t border-neutral-100 pt-4">
                Sudah ingat kata sandi?{' '}
                <button
                  type="button"
                  onClick={() => switchMode('login')}
                  className="font-bold text-brand hover:underline"
                >
                  Kembali ke Masuk
                </button>
              </div>
            </>
          ) : (
            /* ════════ FORM PENDAFTARAN PELANGGAN ════════ */
            <>
              <div className="text-center mb-6">
                <h1 className="font-display text-2xl font-extrabold uppercase text-ink">
                  Buat Akun Baru
                </h1>
                <p className="text-xs text-muted-text mt-1.5 leading-relaxed">
                  Daftar untuk mulai memesan sparepart Ninja 2-Tak favorit Anda.
                </p>
              </div>

              {otpStep === 'form' ? (
                <form onSubmit={handleRequestOtp} className="space-y-4">
                  <Input
                    label="Nama Lengkap"
                    name="name"
                    autoComplete="name"
                    required
                    icon={UserRound}
                    placeholder="Nama Lengkap"
                    value={registerForm.name}
                    onChange={handleRegisterChange}
                    error={fieldErrors.name}
                  />

                  <Input
                    label="Nomor WhatsApp"
                    name="whatsapp"
                    type="tel"
                    autoComplete="tel"
                    required
                    icon={Phone}
                    placeholder="08xxxxxxxxxx"
                    value={registerForm.whatsapp}
                    onChange={handleRegisterChange}
                    error={fieldErrors.whatsapp}
                  />

                  <Input
                    label="Email"
                    name="email"
                    type="email"
                    autoComplete="email"
                    required
                    icon={Mail}
                    placeholder="nama@email.com"
                    value={registerForm.email}
                    onChange={handleRegisterChange}
                    error={fieldErrors.email}
                  />

                  <Input
                    label="Kata Sandi"
                    name="password"
                    type="password"
                    autoComplete="new-password"
                    required
                    icon={LockKeyhole}
                    placeholder="Minimal 8 karakter"
                    value={registerForm.password}
                    onChange={handleRegisterChange}
                    error={fieldErrors.password}
                  />

                  <Input
                    label="Ulangi Kata Sandi"
                    name="confirmPassword"
                    type="password"
                    autoComplete="new-password"
                    required
                    icon={LockKeyhole}
                    placeholder="Ulangi kata sandi"
                    value={registerForm.confirmPassword}
                    onChange={handleRegisterChange}
                    error={fieldErrors.confirmPassword}
                  />

                  <Button type="submit" variant="primary" fullWidth loading={submitting} icon={ShieldCheck}>
                    Kirim Kode OTP
                  </Button>
                </form>
              ) : (
                <form onSubmit={handleRegisterSubmit} className="space-y-4">
                  <div className="p-3.5 bg-neutral-50 border border-neutral-200 rounded-sm text-xs text-neutral-700 leading-relaxed">
                    Kode OTP 6 digit telah dikirim ke{' '}
                    <strong className="text-ink">{registerForm.email}</strong>. Masukkan kode tersebut untuk memvalidasi akun Anda.
                  </div>

                  {devOtpHint && (
                    <div className="p-3 bg-amber-50 border border-amber-200 rounded-sm text-xs text-amber-900">
                      <span className="font-bold block">Mode Lokal (SMTP belum diatur):</span>
                      Kode OTP uji coba Anda: <strong className="font-mono text-sm tracking-widest">{devOtpHint}</strong>
                    </div>
                  )}

                  <Input
                    label="Kode OTP (6 Digit)"
                    name="otp_code"
                    type="text"
                    inputMode="numeric"
                    maxLength={6}
                    required
                    icon={ShieldCheck}
                    placeholder="000000"
                    value={otpCode}
                    onChange={(e) => {
                      setOtpCode(e.target.value.replace(/\D/g, '').slice(0, 6));
                      setFieldErrors((prev) => ({ ...prev, otp_code: null }));
                    }}
                    error={fieldErrors.otp_code}
                    className="font-mono text-center tracking-[0.4em] text-lg font-bold"
                  />

                  <Button type="submit" variant="primary" fullWidth loading={submitting}>
                    Verifikasi & Buat Akun
                  </Button>

                  <div className="flex items-center justify-between pt-2 text-xs">
                    <button
                      type="button"
                      onClick={() => {
                        setOtpStep('form');
                        setOtpCode('');
                        setFieldErrors({});
                      }}
                      className="inline-flex items-center gap-1 text-muted-text hover:text-ink font-medium"
                    >
                      <ArrowLeft className="w-3.5 h-3.5" />
                      Ubah Data
                    </button>

                    <button
                      type="button"
                      disabled={otpCooldown > 0 || submitting}
                      onClick={() => handleRequestOtp()}
                      className={`font-bold ${
                        otpCooldown > 0
                          ? 'text-neutral-400 cursor-not-allowed'
                          : 'text-brand hover:underline'
                      }`}
                    >
                      {otpCooldown > 0 ? `Kirim Ulang (${otpCooldown}d)` : 'Kirim Ulang OTP'}
                    </button>
                  </div>
                </form>
              )}

              <div className="mt-6 text-center text-xs text-muted-text border-t border-neutral-100 pt-4">
                Sudah memiliki akun?{' '}
                <button
                  type="button"
                  onClick={() => switchMode('login')}
                  className="font-bold text-brand hover:underline"
                >
                  Masuk di sini
                </button>
              </div>
            </>
          )}
        </div>

        {/* ── Footer ── */}
        <div className="border-t border-neutral-100 px-6 sm:px-8 py-4 flex items-center justify-between bg-neutral-50/50">
          <Link to="/" className="text-xs text-muted-text hover:text-ink transition-colors">
            ← Kembali ke Katalog
          </Link>
          <span className="text-[11px] text-muted-text">PEPSO PARTS · SeptClouds</span>
        </div>
      </div>
    </div>
  );
}
