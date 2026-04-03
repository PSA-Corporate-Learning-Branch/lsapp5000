# Snowplow Analytics

More formally known as G.D.X. (Government Digital Experience) Dashboards, Snowplow Analytics is a front-end, JavaScript-based analytics platform that allows us to track **anonymous** usage data for our websites. We can gather and view statistics on how many people are visiting what pages, when, and from where, along with detailed information about the devices being used. We **cannot** tie this information to any particular user or demographic group.

[GDX Analytics Dashboards](https://intranet.qa.gov.bc.ca/analytics) is the primary way to access our dashboards. Access documentation and training resources on that website.

**[You have to request access](https://citz-gdx.atlassian.net/servicedesk/customer/portal/1/group/5)** to the dashboards to view them. Talk to your supervisor if you think you need access and don't have it before making a request.

## Kepler Dashboards

For Kepler, Snowplow is NOT implemented at the server level, but we do have dashboards set up for both sides/domains of it:

- [https://gww.bcpublicservice.gov.bc.ca/](https://gww.bcpublicservice.gov.bc.ca/) — "normal" IDIR-protected side
- [https://learn.bcpublicservice.gov.bc.ca/](https://learn.bcpublicservice.gov.bc.ca/) — Public, "Non-IDIR Kepler" or NIK

## Implementation Notes

If you want a page to be registered and tracked for sites/pages on Kepler (either side), you must **manually** place the JavaScript snippet below into the source code of each page. If your web site is static HTML, you need to update every page with the code. If you're using a dynamic scripting language like PHP, you should be able to use an include to add it to your pages.

> Snowplow IS enabled at the server level in our PSA Moodle. **You do NOT need to include the JavaScript snippet in your PSA Moodle courses.**

## The Code Snippet

Place the following JavaScript on your HTML pages, either in the `<head>` section, or at the very bottom of the source code just above the closing `</body>` tag (for performance reasons).

```html
<script>
;(function(p,l,o,w,i,n,g){if(!p[i]){p.GlobalSnowplowNamespace=p.GlobalSnowplowNamespace||[];
p.GlobalSnowplowNamespace.push(i);p[i]=function(){(p[i].q=p[i].q||[]).push(arguments)
};p[i].q=p[i].q||[];n=l.createElement(o);g=l.getElementsByTagName(o)[0];n.async=1;
n.src=w;g.parentNode.insertBefore(n,g)}}(window,document,"script","https://www2.gov.bc.ca/StaticWebResources/static/sp/sp-2-14-0.js","snowplow"));

var collector = 'spt.apps.gov.bc.ca';
window.snowplow('newTracker','rt',collector, {
    appId: 'Snowplow_standalone_PSA',
    cookieLifetime: 86400 * 548,
    platform: 'web',
    post: true,
    forceSecureTracker: true,
    contexts: {
    webPage: true,
    performanceTiming: true
    }
});
window.snowplow('enableActivityTracking', 30, 30);
window.snowplow('enableLinkClickTracking');
window.snowplow('trackPageView');
</script>
```
