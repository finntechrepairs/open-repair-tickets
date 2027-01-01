# Bookings

Let customers choose a time to see you, with a gap to clear up after each one and, if you like, your fee paid first. It is off until an owner switches it on under **Settings**, **Bookings**.

![The calendar: a week of bookings, each with its clearing up time, and an afternoon blocked out](images/calendar.png)

## Switching it on

1. Open **Settings**, **Bookings** and tick **Let customers book a time**.
2. Under **When you are open**, type your hours for each day, such as `9:00-17:00`. For a lunch break, type `9:00-12:30, 13:30-17:00`. Leave a day empty if you are closed. List holidays underneath.
3. Under **Each booking**, set how long one lasts and how long you need to clear up after it.
4. Check your time zone is right under **Settings**, **Shop**. All times are shown as they are at your shop.

Customers can then choose a time in two places:

- **On the request form,** if it is [switched on](customising.md#the-request-form). Choosing a time is optional unless you tick **Everybody who sends the request form has to choose a time**.
- **On their own repair page,** for a repair you already have.

They get an email with the time, what you wrote under **What customers should know**, and a file that adds it to their calendar. You are emailed too.

Use the [spam check](customising.md#the-spam-check) on your request form. Without it, a robot could fill your calendar.

## How the times are worked out

Times start when you open and come one after another: the booking, then the clearing up time, then the next booking. With 30 minutes and 15 to clear up, a shop that opens at 9:00 offers 9:00, 9:45, 10:30 and so on, as long as the booking itself ends before you close.

| Setting | What it does |
|---|---|
| How long it lasts | 15 minutes to 8 hours |
| Time to clear up after it | Nobody can book this time. Up to 4 hours, or 0 for none |
| How many at the same time | Up to 20, if several of you see customers |
| Notice you need | Customers cannot book, move or cancel closer to the time than this |
| How many days ahead | Up to 90 |

Changing these affects new bookings only. Ones already made keep their time and length.

## The calendar

Press **Calendar** on the ticket board for a week at a time. Press a booking to open its ticket.

- **Block out time** keeps part of a day free, such as for lunch or a delivery. For whole days, use the list of holidays in Settings.
- **To book somebody in yourself,** open their ticket and press **Book a time**. Choose a free time, or **Another time** for any day, time and length. You are warned if it overlaps something.
- **To move or cancel one,** use the same box. Untick **Email the customer** if you have told them already.

Cancelling or archiving a repair gives up its time. The app sends no reminders, so the calendar file, which has a reminder two hours before, is the customer's prompt.

## Your fee up front

You can ask for your fee, such as a bench fee or a deposit, before a time is theirs.

1. [Set up Stripe](stripe.md) and go live. Bookings never ask for a fee in test mode.
2. Set your fee under **Settings**, **Payments**, **Your fee**.
3. Under **Settings**, **Bookings**, tick **Customers pay your fee to book** and write what happens to the fee if they cancel. Customers see this before they pay.

What happens then:

1. The customer chooses a time, and it is held for 30 minutes while they pay on Stripe's page.
2. **Paid:** the booking is confirmed, and both of you are emailed.
3. **Not paid in time:** others can book it again at once. Shortly after, the payment link is closed and the customer is told they have not been charged. Their request stays on your board.
4. **Paid just too late:** if the time is still free, they get it. If somebody else has it, the customer is asked to choose another without paying again. You are emailed, and the ticket is marked **Needs a new time**.

![Three phone screens: choosing a time with the fee shown, the time held until it is paid, and the booking confirmed](images/booking-phones.png)

Good to know:

- The fee is paid once for each repair. Moving a booking costs nothing more.
- Times you give out yourself need no fee. To let somebody off while their time is held, press **Keep it without the fee**.
- **The app never refunds the fee by itself,** even when a customer cancels. Do that in Stripe, from the ticket.
- The fee is not taken off the bill by itself either. **Make the bill** has a button for that.

### Can you keep the fee if they cancel?

Not always, and what you write in Settings does not change that. This is not legal advice, so check the rules where you are.

In the UK, the [Competition and Markets Authority's guidance](https://www.gov.uk/government/publications/cancelling-goods-or-services-guide-for-consumers/cancelling-goods-or-services) says that, in general, a business can keep only enough to cover what the cancellation actually cost it. A deposit that is not refundable should be a small part of the total price. Customers who book online may also have a [right to cancel](https://www.gov.uk/online-and-distance-selling-for-businesses) for a time afterwards.

## Good to know

- Everything is checked again when a customer presses the button, so two people cannot book the last place at the same moment.
- A customer can change their booking up to 12 times a day.
- Switching bookings off hides the calendar and stops new ones. Customers still see a booking they have.
- The app does nothing while nobody is using it. The email to somebody who did not pay in time goes out the next time your ticket board or their page is open.
- The calendar does not connect to Google Calendar or Outlook.
- Bookings are forgotten after about 13 months. The ticket's history still says when they were.
