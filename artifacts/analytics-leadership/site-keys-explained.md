# Site keys, in plain language

A **site key is a content label carried by the beacon**. It tells LSApp which course or group of content a visit should count toward. This capability already exists in the analytics branch; it was not added for the presentation.

Despite the name, a key does not have to represent a whole website or a single domain.

| Example | What happens |
| --- | --- |
| `DEMO-101` — the fictional LSApp course ID used in the deck | The course automatically accepts its own ID as a key, so eligible beacon traffic can count toward that course’s Front-end Stats tab. Use the LSApp course ID, which is not necessarily the ELM item code. |
| `partner-learning-hub` — a custom label | Incoming traffic is grouped under that label in the Beacon report. The label alone does not create a course or guarantee a course match. An administrator can map it to an existing course. |
| The same course key on pages across two external domains | Those visits can contribute to the same course while the Beacon report still shows the hosts reporting. No separate course is needed for each domain. |

The Beacon screen generates a snippet containing `data-site="YOUR-KEY"`. The browser sends that label with the page location in its image request. When LSApp processes the server logs, an exact site-key mapping takes priority; otherwise it tries the configured host and folder mappings. The generator accepts letters, digits, dots, dashes, underscores and colons, up to 80 characters.

**It is not a learner ID, password, API secret or proof of the originating website.** The key is visible in the page source and is supplied by the browser. It organizes reported traffic; it does not authenticate it. Someone could submit a misleading key, so beacon counts are basic usage signals. The branch excludes beacon traffic from the content-inventory feed used in file-retirement decisions.

The privacy handling of a visitor is separate from the content label: a request to an authenticated server can still have an IDIR in the underlying server log, and the analytics processing then applies its configured minimization and retention rules. Choosing a key does not change those rules.

For leadership, the useful explanation is: **“A simple content label lets visits from different websites flow into the right course report.”** The implementation details can stay in questions after the recording.

Implementation references, pinned to the version used for this demo:

- [Beacon screen and snippet generator](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/analytics/beacon.php)
- [Browser beacon](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/analytics/a.js)
- [Attribution rules and reporting](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_service.php)
- [Content-inventory feed](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/1c5a7617b33c6a35aba2027f1c5c4fef11546c73/includes/analytics_content_feed_service.php)
