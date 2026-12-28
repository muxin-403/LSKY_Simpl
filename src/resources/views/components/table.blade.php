<div class="ls-card w-full overflow-x-auto">
    <table class="ls-table divide-y divide-line">
        <thead>
        <tr>
            @foreach($columns as $column)
                <th scope="col" class="ls-th">{{ $column }}</th>
            @endforeach
        </tr>
        </thead>
        <tbody class="divide-y divide-line">{{ $slot }}</tbody>
    </table>
</div>
