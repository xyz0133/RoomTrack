// Nationally declared Philippine holidays and special days from current annual proclamations.
const PHILIPPINE_SPECIAL_DAYS = {
  2026: [
    ['2026-01-01', "New Year's Day", 'Regular holiday'], ['2026-02-17', 'Chinese New Year', 'Special non-working day'],
    ['2026-02-25', 'EDSA People Power Revolution Anniversary', 'Special working day'], ['2026-03-20', "Eid'l Fitr", 'Regular holiday'],
    ['2026-04-02', 'Maundy Thursday', 'Regular holiday'], ['2026-04-03', 'Good Friday', 'Regular holiday'],
    ['2026-04-04', 'Black Saturday', 'Special non-working day'], ['2026-04-09', 'Araw ng Kagitingan', 'Regular holiday'],
    ['2026-05-01', 'Labor Day', 'Regular holiday'], ['2026-05-27', "Eid'l Adha", 'Regular holiday'],
    ['2026-06-12', 'Independence Day', 'Regular holiday'], ['2026-08-21', 'Ninoy Aquino Day', 'Special non-working day'],
    ['2026-08-31', 'National Heroes Day', 'Regular holiday'], ['2026-11-01', "All Saints' Day", 'Special non-working day'],
    ['2026-11-02', "All Souls' Day", 'Special non-working day'], ['2026-11-30', 'Bonifacio Day', 'Regular holiday'],
    ['2026-12-08', 'Feast of the Immaculate Conception', 'Special non-working day'], ['2026-12-24', 'Christmas Eve', 'Special non-working day'],
    ['2026-12-25', 'Christmas Day', 'Regular holiday'], ['2026-12-30', 'Rizal Day', 'Regular holiday'],
    ['2026-12-31', 'Last Day of the Year', 'Special non-working day']
  ],
  2027: [
    ['2027-01-01', "New Year's Day", 'Regular holiday'], ['2027-02-06', 'Chinese New Year', 'Special non-working day'],
    ['2027-02-25', 'EDSA People Power Revolution Anniversary', 'Special working day'], ['2027-03-25', 'Maundy Thursday', 'Regular holiday'],
    ['2027-03-26', 'Good Friday', 'Regular holiday'], ['2027-03-27', 'Black Saturday', 'Special non-working day'],
    ['2027-04-09', 'Araw ng Kagitingan', 'Regular holiday'], ['2027-05-01', 'Labor Day', 'Regular holiday'],
    ['2027-06-12', 'Independence Day', 'Regular holiday'], ['2027-08-21', 'Ninoy Aquino Day', 'Special non-working day'],
    ['2027-08-30', 'National Heroes Day', 'Regular holiday'], ['2027-11-01', "All Saints' Day", 'Special non-working day'],
    ['2027-11-02', "All Souls' Day", 'Special non-working day'], ['2027-11-30', 'Bonifacio Day', 'Regular holiday'],
    ['2027-12-08', 'Feast of the Immaculate Conception', 'Special non-working day'], ['2027-12-24', 'Christmas Eve', 'Special non-working day'],
    ['2027-12-25', 'Christmas Day', 'Regular holiday'], ['2027-12-30', 'Rizal Day', 'Regular holiday'],
    ['2027-12-31', 'Last Day of the Year', 'Special non-working day']
  ]
};
function philippineSpecialDays(year) {
  return (PHILIPPINE_SPECIAL_DAYS[year] || []).map(([date, title, type]) => ({ id:`ph-special-${date}`, date, endDate:date, title, type, description:'Nationwide Philippine holiday or special day.', builtIn:true }));
}
