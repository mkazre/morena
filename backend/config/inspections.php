<?php

/*
| Property Condition Report & Defect Inspection Checklist (Addendum Annexure A).
| Room types and their checklist items, exactly as on the Morena form. The web and mobile apps both render
| from this (GET /inspections/template), so editing it here changes the checklist everywhere.
| "rating" items are scored 1 (good) – 5 (bad) instead of a condition.
*/
$room = ['Floor & floor coverings / tiles', 'Plugs', 'Cupboards', 'Walls & ceiling', 'Doors', 'Door lock(s)',
    'Light fittings and switches', 'Windows and frames', 'Keys', 'Quality of painting', 'Smoke detector'];

return [
    'conditions' => [
        'good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor', 'damaged' => 'Damaged / missing', 'na' => 'N/A',
    ],
    // How much worse an outgoing condition is than incoming (for the deposit summary).
    'severity' => ['good' => 0, 'fair' => 1, 'poor' => 2, 'damaged' => 3, 'na' => null],
    'rating_items' => ['Quality of painting'],

    'room_types' => [
        'lounge' => ['label' => 'Lounge', 'repeatable' => false, 'items' => [...$room, 'Fireplace', 'Other']],
        'kitchen' => ['label' => 'Kitchen', 'repeatable' => false, 'items' => [
            'Floor & floor coverings / tiles', 'Plugs', 'Cupboards', 'Walls & ceiling', 'Door(s)', 'Door lock(s)',
            'Light fittings and switches', 'Window(s) and frames', 'Blinds', 'Keys', 'Quality of painting', 'Cabinets',
            'Oven', 'Stove', 'Extractor fan', 'Scullery', 'Pantry', 'Sink(s)', 'Garbage disposal', 'Drains', 'Pipes',
            'Geyser', 'Smoke detector', 'Other',
        ]],
        'dining' => ['label' => 'Dining room', 'repeatable' => false, 'items' => [...$room, 'Fireplace', 'Other']],
        'bedroom' => ['label' => 'Bedroom', 'repeatable' => true, 'items' => [...$room, 'Other']],
        'bathroom' => ['label' => 'Bathroom', 'repeatable' => true, 'items' => [
            'Floor & floor coverings / tiles', 'Cupboards / cabinets', 'Walls & ceiling', 'Doors / door lock(s)',
            'Light fittings and switches', 'Windows / blinds', 'Keys', 'Quality of painting', 'Geyser', 'Bath', 'Toilet',
            'Basin', 'Shower / shower door', 'Other',
        ]],
        'reception' => ['label' => 'Reception / other room', 'repeatable' => true, 'items' => [
            'Floor & floor coverings / tiles', 'Plugs', 'Cupboards', 'Walls & ceiling', 'Doors', 'Door lock(s)',
            'Light fittings and switches', 'Windows and frames', 'Keys', 'Smoke detector', 'Fireplace', 'Other',
        ]],
        'outside' => ['label' => 'Other area', 'repeatable' => false, 'items' => [
            'Air conditioning', 'Stair(s) & hallway(s)', 'Garden(s)', 'Pool', 'Patio, terrace, deck etc', 'Parking area(s)',
            'Other',
        ]],
    ],

    // Rooms a new inspection starts with; agents add/remove bedrooms, bathrooms and other rooms.
    'default_rooms' => ['lounge', 'kitchen', 'dining', 'bedroom', 'bedroom', 'bathroom', 'outside'],

    'meters' => ['electricity' => 'Electricity meter', 'water' => 'Water meter', 'gas' => 'Gas meter'],

    'acknowledgements' => [
        'ack_house_rules' => 'I/we acknowledge that we received the house rules of the Body Corporate / HOA of the rental property.',
        'ack_pet_vaccinations' => 'I/we acknowledge that the vaccination certificates of all relevant pets are attached.',
    ],
    'declaration' => 'I/we acknowledge that the :type inspection was done on :date at :time with the agent at the above rental address. We accept and declare that the property condition is as per this report.',

    // Uploads: photos are resized on the device; large videos arrive in chunks (shared hosting caps a request at ~12 MB).
    'max_photo_mb' => 15,
    'max_video_mb' => 250,
    'chunk_mb' => 4,
];
