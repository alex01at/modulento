<?php

declare(strict_types=1);

// See de.php. Also used for languages without a file of their own.
return [
    'imprint' => [
        'title' => 'Legal notice',
        'slug' => 'legal-notice',
        'body' => <<<'HTML'
            <p>✎ This is a template, not legal advice. Fill in everything marked with a pencil, delete what does not apply to you, and have the text checked. Then delete this paragraph as well.</p>
            <h2>Responsible for this website</h2>
            <p>{name}<br>✎ Street and number<br>✎ Postcode and town<br>✎ Country</p>
            <h2>Contact</h2>
            <p>Email: {email}<br>✎ Phone number</p>
            <h2>Representation and register</h2>
            <p>Represented by: ✎ name and position, for example the chair<br>Register: ✎ name and number, for example the register of associations<br>VAT ID: ✎ number, if there is one</p>
            <h2>Purpose and responsibility for content</h2>
            <p>✎ Purpose of the club or business<br>Responsible for the content: ✎ name and address</p>
            HTML,
    ],
    'privacy' => [
        'title' => 'Privacy policy',
        'slug' => 'privacy-policy',
        'body' => <<<'HTML'
            <p>✎ This is a template, not legal advice. Fill in everything marked with a pencil, delete what does not apply to you, and have the text checked. Then delete this paragraph as well.</p>
            <h2>Who is responsible</h2>
            <p>{name}<br>✎ Address<br>Email: {email}</p>
            <h2>Visiting the website</h2>
            <p>When a page is opened, the server processes technical details such as the IP address, the time, the page and the browser, so that the website can be delivered and stays secure. The legal basis is our legitimate interest in running it securely (Art. 6(1)(f) GDPR). These details are kept for ✎ period, ask the provider of the server.</p>
            <p>The server is run on our behalf by: ✎ name and address of the provider.</p>
            <h2>Cookies</h2>
            <p>The website sets one cookie that is technically necessary for forms and for signing in. It is deleted when you close the browser. If you choose to stay signed in, a second one recognises you.</p>
            <p>✎ Name further cookies and embedded services, for example maps, videos or statistics. Otherwise delete this paragraph.</p>
            <h2>Account</h2>
            <p>For an account we store your email address, your password in encrypted form and what you enter yourself. We need this so that you can use the website (Art. 6(1)(b) GDPR). When the account is deleted we delete these details too, unless the law requires us to keep them.</p>
            <h2>Members</h2>
            <p>✎ Only for clubs, otherwise delete this section: We process the details of members that we need for the membership, for example name, address, date of birth, contact details, fees and bank details (Art. 6(1)(b) GDPR). We publish photos and names only with consent (Art. 6(1)(a) GDPR), which can be withdrawn at any time. ✎ Say who receives data, for example an umbrella organisation, and how long it is kept after someone leaves.</p>
            <h2>Contact and forms</h2>
            <p>If you write to us or send a form, we process your details to deal with your request (Art. 6(1)(b) or (f) GDPR). ✎ Say how long requests are kept.</p>
            <h2>Your rights</h2>
            <p>You can ask for access to your data, for its correction, deletion, restriction and transfer, object to the processing, and withdraw consent at any time. Write to us at {email}. You can also complain to the data protection authority: ✎ name and website of the authority responsible.</p>
            <p>Last updated: ✎ date</p>
            HTML,
    ],
];
