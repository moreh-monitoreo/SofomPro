<table class="signatures">
    <tr>
        @foreach ($signers as $signer)
            <td>
                <div class="line">
                    <strong>{{ $signer['title'] }}</strong><br>
                    {{ $signer['name'] ?: 'Nombre y firma' }}
                </div>
            </td>
        @endforeach
    </tr>
</table>
<p class="muted" style="margin-top: 10px;">Lugar y fecha: ______________________________________</p>
