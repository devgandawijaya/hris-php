@extends('errors.layout')

@section('code', '403')
@section('title', 'Akses Tidak Diizinkan')
@section('message', ($exception?->getMessage() ?: 'Maaf, akun Anda tidak memiliki izin untuk membuka halaman atau melakukan tindakan ini. Silakan hubungi administrator HR perusahaan Anda jika merasa ini sebuah kekeliruan.'))
