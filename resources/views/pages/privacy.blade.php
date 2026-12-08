@extends('layout')
@section('title', 'Privacy · Trip Planner')
@section('content')
<h1>Privacy</h1>
<div class="card">
  <p><strong>What we keep:</strong> the trip you type, its dates and number of travelers, and the plan we build. Anyone with a plan's link can view that plan, so don't include personal details in your request.</p>
  <p><strong>What we don't collect:</strong> no account, name, email or payment details. Your IP address is held for about a day only to limit how many plans one visitor can start; it is not stored with your plan.</p>
  <p><strong>Who else sees your request:</strong> it is sent to an AI service to build the plan: Google Gemini (free tier) first, Groq if Gemini is busy, and an AI model through the Fire API gateway as a last resort. Google may use what is sent to its free tier to improve its products, so don't put personal details (names, phone numbers, passport numbers) in your request. Place names and coordinates are also sent to the public data sources listed on <a href="{{ route('about') }}">How it works</a>.</p>
  <p><strong>Booking links</strong> take you to other sites with their own privacy policies.</p>
</div>
@endsection
