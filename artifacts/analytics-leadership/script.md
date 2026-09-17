

We've had a long-standing need for access data about our courses. From LearningHUB to completion, we have huge gaps in our knowledge.

Randy has done heroic work putting together the data that we can access from within ELM into a substantial PowerBI dashboard, but we're only seeing _part_ of the learner journey there.

How do people get into ELM to register? After they register for a course, what content do they access? What does their path look like?

There's a distinction to be made at this point, as there are different kinds of data that are required to build the connections we seek to make.

The PowerBI dashboard works off data that I would classify as "back-end analytics" data that captures specific points along the way within a single platform (ELM here):

1. Enrol/Register.
2. Launch the course content.
3. Marked complete.

Each learner action is recorded in a structured way in the database and we use that to build the current dashboard.

This is the most important info we gather.

But there's another kind of ambient data that learners create just by moving through the system(s) whether they act on anything or not. This is "front-end analytics" (FEA).

If registration and commpletion dates are signposts in the ground, ambient data is the network of footprints left along the trail between the posts.

While we currently have a decent view of the signposts, the paths that people walk to get to them are nearly invisible to us. Inference only gets you so far.

The standard solution to get ambient data is to employ a front-end analytics platform.

The most popular commerical product is Google Analytics (GA). Matomo--a name you might recognize--is an open-source, self-hostable clone of GA.

These platforms exist on the concept that if you want to see if someone visited a page or not, you can place a small snippet of code within that page's source that reports back to an external server, thus tracking that "view" as a "hit."

Because these snippets can execute code on the users computer, they can capture many kinds of information which can be used to create user profiles for tracking people across domains using "fingerprinting".

This approach is powerful, but it has several drawbacks: 

- if the page you want to track doesn't have the snippet, you can't track it.
- the snippet gathers information on the client, then transmits it to another server for processing and display. 
- the overhead for these platforms is considerable. They aren't fast drop-in solutions that are easy to manage. It's akin to standing up a new Moodle installation if you self-host them. It's multiple FTEs to manage. If you don't self-host, you pay.
- we are generally restrained by the Privacy Act (PA) from building the kinds of profiles these tools facilitate.

For example, the PSA self-hosts an installation of Matomo specifically for use of the WordPress platform that the LearningHUB lives on. It has been configured to anonymize user data in a PA compliant way.

We've then also configured WordPress so that every site can opt-in to having the Matomo tracking code auto-included into its template. We've done this for LearningHUB.

To access the stats Matomo collects for the LearningHUB, you have to first request access to the platform. CLB doesn't own it so it's a process. It's not open for any sites outside the PSA WordPress platform.

When you've got access, you then go to the Matomo installation and login, and then navigate it's (pretty complex) UI to get at the numbers for LearningHUB pages.

If you're a dedicated analytics person who is knowledgeable about the kinds of data being collected, you can answer very sophisticated questions about user behaviour within the given pages where the tracking code is installed. And it's all fairly straight-forward. But these are not skills that a person can pick up by taking some easy 1-4 hour course or another. There are many educational resources available, but to use the data from these systems in a good way takes a skilled practioner with real-world experience and multiple semesters of foundational training behind them, especially if you're not already a technical person.

But we do have Matomo analytics running on the LearningHUB and we can tell you a lot about how many people are visiting various course pages and clicking that "Launch" button. Most of that info is useless to us, but the basic metrics that "front-end analytics includes are:

- [LIST OF FEA FEATURES HERE]

Let's say that we had unrestricted access to the PSA Matomo and we could add other web sites to it's allowlist. We could start tracking front-end analytics on Kepler course content!

Doing FEA on Kepler exposes a huge blind spot for us. Being able to see how people move through the system and what materials they're accessing can answer many different questions.

But Kepler has **hundreds** of courses on it, authored using different tools and technologies by many different people. There is no template that we can employ that would allow us to put the Matomo track code on all those pages. Any given course might have dozens of pages that we'd like to track and we'd need alter each of them to include them. A hundred courses might mean adding thousands of tracking codes manually.

This would make adoption of Matomo a tool for new courses moving forward and would force us to make resources choices to retrofit existing courses to get them included in the system.

And even then, accessing the numbers that Matomo generates for each course would still require specialized access and the skills to use the complex UI.

The cost benefit ratio starts to fail the closer you look at it.

All is not lost! There is another way.

This is where we get to benefit from my wisdom from having lived through the dawn of the internet :)

A web server is the piece of software running on a computer that actually answers your request for "Page ABC."

You click a link to a web page and that page's server answers with the content.

By default, all web servers log every request made of them into a file hidden deep in the system. It's not very human-readable. But it's there.

You can turn these logs on/off but they are almost always on by default and they live on the system until they're pruned.

The server logs each request, but what does it log?

As it happens, almost all the pertinent info we want to get out of FEA platforms is accounted for by the presence of the logs.

For all the access questions we've received from CLPs about their content, they are **all** answered by the data in those logs files, no code snippets needed.

Kepler is no exception to this. We have access logs for public Kepler going back about a year. The private side of Kepler only has logs going back to Aug 15 of this year, but that data is now being collected and is extremely useful for us.

The data we need is literally already being collected on the server and is just sitting there. For every file on the server, again no snippet needed.

Several things had to happen for me to realize the opportunity to present itself but once it did, it was a pretty easy task.

I've updated LSApp to read and parse those log files.

We can tie the LSApp course listing to them directly, exposing a per-course dashboard of exactly the kinds of statistics that we need to make decisions and provide to partners.

This data becomes self-serve. 

Stewards just go to their course page and get a detailed breakdown of how many people are accessing what pages inside their course content; where did they come from? where did they go? how does this change over time?

CLPs also see this data right on their admin panel for eligible courses.

And that's not all! We also have a clever way to track data on course content that *isn't* on Kepler. Using the same code snippet method that Matomo uses, we can also provide course creators a tracking snippet that will register views within the same LSApp UI. For example, we could put a code snippet in a Moodle course and it would report back to LSApp.

This LSApp extension to read its own servers log files currently lives on a development branch running on my local computer. It seems to work well with the fake data that I've generated for testing it.

I'm at a point where in order to proceed, we'd need to merge the work into production and test it against real data.

Over the years, I've been repeatedly asked for exactly this data from dozens of different people and interested parties. It has consumed a considerable amount of time and capacity to train a half-dozen different colleagues on accessing for themselves and in providing the data myself in an ad hoc, manual fashion. 

I've always know that this taking this approach was possible and I've proposed it numerous times over the years, but the investment cost in creating the code was prohibitvely expensive and LSApp wasn't then a good enough base to build a feature like this upon. 

