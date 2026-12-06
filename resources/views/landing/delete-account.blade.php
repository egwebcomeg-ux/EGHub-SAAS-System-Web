@extends('layouts.landing')
@section('title', __('Delete your account') . ' · EgHub')
@section('description', __('How to have your EgHub account and its data deleted, including in the EgHub Android apps.'))

@section('page')
<x-landing.legal :title="__('Delete your account')" :updated="__('Last updated: :date', ['date' => '2026/12/05'])" current="delete-account">

    @if (app()->getLocale() === 'en')
        <p>This page explains how to have an EgHub account and its data deleted. It applies to the website and to the EgHub Android apps by EgWeb.com.eg: EgHub POS, EgHub for Restaurants, EgHub Waiter, EgHub Driver and EgHub Kiosk. All of them sign in to the same EgHub account.</p>
        <h2>1. Staff accounts (cashier, waiter, driver, kitchen)</h2>
        <p>Staff accounts are created and owned by the restaurant you work for. Ask the restaurant owner or manager to remove your account, or write to us (below) from the email of your account and we pass the request to the restaurant and make sure it is done.</p>
        <h2>2. Restaurant accounts</h2>
        <p>The restaurant owner can ask us to delete the restaurant account and all its data. Send the request from the owner's email, or on WhatsApp from the owner's mobile, and include the restaurant's name or link:</p>
        @if ($contactEmail !== '' || $contactWhatsApp !== '')
            <ul>
                @if ($contactEmail !== '')<li>Email: <a href="mailto:{{ $contactEmail }}" class="font-semibold text-brand-700 underline" dir="ltr">{{ $contactEmail }}</a></li>@endif
                @if ($contactWhatsApp !== '')<li>WhatsApp: <a href="{{ $contactWhatsAppUrl }}" target="_blank" rel="noopener" class="font-semibold text-brand-700 underline" dir="ltr">{{ $contactWhatsApp }}</a></li>@endif
            </ul>
        @else
            <p>Contact support from your dashboard.</p>
        @endif
        <p>We confirm the request with you, then delete the account within 30 days.</p>
        <h2>3. What is deleted and what is kept</h2>
        <ul><li>Deleted: the user accounts, the menu, orders, customers and guests' data, reservations, settings, uploaded images and the restaurant's pages.</li><li>Kept: subscription invoices and payment records, for as long as Egyptian law requires. Copies inside our backups go away as those backups are replaced.</li></ul>
        <h2>4. Guests</h2>
        <p>If you ordered from a restaurant that uses EgHub, that restaurant controls your data. Ask the restaurant first; you can also write to us and we help. More details are in the <a href="{{ route('privacy') }}" class="font-semibold text-brand-700 underline">privacy policy</a>.</p>
    @else
        <p>الصفحة دي بتشرح إزاي تطلب مسح حساب EgHub وبياناته. ده ينطبق على الموقع وعلى تطبيقات EgHub للأندرويد من EgWeb.com.eg: كاشير EgHub، وEgHub للمطعم، وويتر EgHub، وEgHub للطيار، وكشك EgHub. كلهم بيدخلوا بنفس حساب EgHub.</p>
        <h2>١. حسابات الموظفين (كاشير، ويتر، طيار، مطبخ)</h2>
        <p>حسابات الموظفين بيعملها المطعم اللي بتشتغل فيه وهي تبعه. اطلب من صاحب المطعم أو المدير يشيل حسابك، أو ابعتلنا (تحت) من إيميل حسابك وإحنا نوصّل الطلب للمطعم ونتأكد إنه اتنفّذ.</p>
        <h2>٢. حسابات المطاعم</h2>
        <p>صاحب المطعم يقدر يطلب مننا نمسح حساب المطعم وكل بياناته. ابعت الطلب من إيميل صاحب المطعم، أو واتساب من موبايله، واكتب اسم المطعم أو رابطه:</p>
        @if ($contactEmail !== '' || $contactWhatsApp !== '')
            <ul>
                @if ($contactEmail !== '')<li>الإيميل: <a href="mailto:{{ $contactEmail }}" class="font-semibold text-brand-700 underline" dir="ltr">{{ $contactEmail }}</a></li>@endif
                @if ($contactWhatsApp !== '')<li>واتساب: <a href="{{ $contactWhatsAppUrl }}" target="_blank" rel="noopener" class="font-semibold text-brand-700 underline" dir="ltr">{{ $contactWhatsApp }}</a></li>@endif
            </ul>
        @else
            <p>كلّم الدعم من لوحة التحكم.</p>
        @endif
        <p>بنأكّد الطلب معاك، وبعدها بنمسح الحساب خلال ٣٠ يوم.</p>
        <h2>٣. إيه اللي بيتمسح وإيه اللي بيفضل</h2>
        <ul><li>بيتمسح: حسابات المستخدمين، والمنيو، والطلبات، وبيانات العملاء والزباين، والحجوزات، والإعدادات، والصور المرفوعة، وصفحات المطعم.</li><li>بيفضل: فواتير الاشتراك وسجلات الدفع، للمدة اللي القانون المصري بيطلبها. والنسخ اللي جوه الباك أب بتختفي لما الباك أب ده يتبدّل بأحدث منه.</li></ul>
        <h2>٤. الزباين</h2>
        <p>لو طلبت من مطعم بيستخدم EgHub، المطعم ده هو المسؤول عن بياناتك. كلّم المطعم الأول، وتقدر كمان تبعتلنا وإحنا نساعدك. التفاصيل في <a href="{{ route('privacy') }}" class="font-semibold text-brand-700 underline">سياسة الخصوصية</a>.</p>
    @endif
</x-landing.legal>
@endsection
