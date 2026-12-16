# Proxmotion IPMI

**Concept proposal · Documentation only · No release scheduled**

An optional companion to [Proxmotion](https://github.com/proxmotion-devs/proxmotion) for operators who want to answer three questions:

- Which physical servers need attention, and what changed?
- How much electricity did each node consume today and this billing period?
- How much did that energy cost at the tariff in effect when it was used?

The first proposed pilot covers a Dell PowerEdge R630 with iDRAC8 and an IBM System x3650 M4 with IMM2. Actual sensor and energy coverage still needs verification. The name IPMI is a project label. The module may use Redfish, IPMI, SNMPv3 or a vendor interface according to what the controller supports.

## Planning documents

- [Product and integration plan](PLAN.md) covers the operator experience, module boundary, device compatibility and alerting.
- [Energy accounting](ENERGY.md) defines measurement quality, pricing, missing data and a worked example in TRY.
- [Milestones and hardware validation](ROADMAP.md) defines decisions and acceptance criteria before any release.

This repository follows the separate distribution model of the WHMCS and WISECP integrations. The proposed module has its own release cycle. The core panel roadmap has no dependency on this project. No module loader or installation contract is assumed.

All capabilities described here are proposals. The next decision is how an optional module should connect to the panel. Development starts only after that decision and explicit approval.
