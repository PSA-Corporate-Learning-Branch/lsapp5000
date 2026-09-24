We've had a long-standing need for better information about how people use our courses. From LearningHUB to completion, there are large gaps in what we can see.

Randy has done heroic work turning the data we can access in ELM into a substantial Power BI dashboard. But we're only seeing part of the learner journey there.

How do people find our courses? Once they register, which materials do they actually access? Which resources keep getting used, and which ones might need attention?

The ELM data gives us important milestones: registration, course launches, and recorded completion. Those are the signposts. What's much harder to see is the activity between them—the footprints along the trail.

That's where web analytics comes in.

A common approach is to add a small piece of tracking code to a website and use a platform like Google Analytics or Matomo to turn that activity into reports.

We already have Matomo running on LearningHUB through the PSA's WordPress platform. It helps us understand traffic to our course pages and use of the Launch button, but once a learner leaves the hub, Matomo stops reporting. While we have clear signposts for what they do in ELM, we cannot see what happens on Kepler at all.

CLB doesn't own PSA Matomo. Access to it goes through another team, and the current arrangement doesn't extend to our Kepler course content. Getting useful answers also takes time and familiarity with the reporting tools. These are not particularly easy skills to build.

Extending the Matomo approach to Kepler would help, but it would take significant coordination and ongoing support. Kepler holds hundreds of courses, built with different tools by different people. Adding tracking code across that collection would be a substantial job.

We have been investigating other options. We could self-host our own version of Matomo, or look further into using the broader BC Gov platform known as "Snowplow," but doing so would create a long and costly process that is difficult to prioritize.

Meanwhile, we have another source of information already available.

When someone requests a page or file from Kepler, the server can record that request in an access log. Kepler already keeps these logs. They aren't useful reports on their own, but they contain much of the information behind the routine questions we keep getting.

Which course materials are being accessed? How often? Is use increasing or decreasing? Which websites are sending people to them?

We can answer those questions without opening every course and adding tracking code.

We've built an extension to LSApp that reads those logs and connects the activity to our existing course records.

That puts a course's usage information right beside the other information we already maintain about it.

A steward opens the course record and sees page requests, downloads, and trends over time. Where authenticated access gives us the information, we can also report on ministry participation. Public traffic gives us activity counts, rather than a reliable count of individual learners, but it's all very valuable information that *we're already collecting*.

For supported courses managed by our Corporate Learning Partners, their admins can access reports for their own content directly through a LearningHUB dashboard.

This is the practical change: for supported courses, routine reporting becomes self-serve. People can get answers when they need them, instead of asking someone to pull together another report.

The people responsible for a course shouldn't have to become analytics specialists just to find out whether their content is being used. The reports belong where they're already managing the course, in terms they can understand and use when talking with their partner without taking extensive training.

We're even providing a solution for content not hosted on Kepler, such as Moodle or the LearningHUB or any other domain where we control the content. We've also built a small tracking snippet that can feed view counts into the same LSApp reports. The host does have to allow this. So, for example, we can't track YouTube content, but it will cover many cases.

This approach for the LearningHUB would remove our reliance on Matomo entirely.

These numbers simply show use. They don't prove that someone read a page or learned from it, and this first version doesn't attempt to reconstruct a person's complete journey across our systems. It adds useful evidence alongside our completion records and learner feedback.

The work is currently on a development branch, running locally on my laptop with generated test data. The next step is to validate it against real server data and prepare a controlled rollout.

Over the years, I've been asked for this information repeatedly. We've spent considerable time both producing reports manually and helping numerous colleagues learn how to get the numbers themselves. It's not very sustainable.

This is the most basic level of reporting we need, whatever direction we take next. We have a working implementation to evaluate that does a lot with very little. I believe it's the path of least resistance and provides the kind of low effort/high impact solution we require here.

We need to know where our content is being used, which resources people access, and how that changes over time. A larger platform would still need to answer those same questions and make the answers accessible to the people responsible for the courses.

My estimate is that this simple approach could address roughly 90% of the routine content-use reporting needs people bring to us. That's the opportunity: meet most of the immediate need with a focused addition to a system we already use.

We can then use real experience to identify what's missing and decide whether those remaining needs justify a larger investment. That gives us a clearer basis for making any decisions.

It will still need maintenance and support. But we can make that a much smaller and defined piece of work now, while leaving the broader platform decision open for future discussion.

The course mappings, reporting needs, and experience we gain will help inform that decision, even if we eventually change tools.

The need is already here. Whatever we build or buy later, this is the minimum capability we should have. We have a pragmatic way to deliver it now.

